<?php

declare(strict_types=1);

namespace App\Groups\Application;

use App\Game\Application\Edit\HandResults;
use App\Game\Application\Query\GameFilter;
use App\Game\Application\Query\GameReader;
use App\Game\Application\Query\GameSort;
use App\Game\Application\Query\StoredGame;
use App\Groups\Domain\NameKey;
use App\Groups\Infrastructure\GroupMirror;
use App\Groups\Infrastructure\GroupRepository;
use App\Groups\Infrastructure\GroupRow;
use App\Models\GameGroup;
use App\Models\Group\PlayerPayInfoDto;
use Lsr\LgDomain\Group\LegacyGroupMapper;
use Lsr\LgDomain\Group\SessionGroup;
use Lsr\Orm\ModelRepository;

/**
 * A group of the old drawer becomes a session group, once: its people are the names in its games, the games it counted
 * as paid are its oldest ones. Run for all groups by `groups:migrate`, and for a single one when somebody opens it.
 */
final readonly class GroupAdoption
{
    public function __construct(
        private GroupMirror     $mirror,
        private GroupRepository $repository,
        private GameReader      $games,
    ) {
    }

    /**
     * Inside {@see GroupChanges::games()}: it writes the links of stored games.
     *
     * @return bool False when it was a session group already
     */
    public function adopt(GroupRow $group): bool {
        if ( ! $this->mirror->adopt($group)) {
            return false;
        }

        $stored = $this->games->find(new GameFilter(groupId: $group->id), GameSort::Start, descending: false);
        $games = array_map(static fn (StoredGame $game) => $game->game, $stored);

        // The mapper keeps nothing of the name, which the old drawer let be empty
        $session = new SessionGroup(trim($group->name) === '' ? '-' : $group->name, $group->createdAt);
        new LegacyGroupMapper(NameKey::of(...))->fill($session, $games, $this->payments($group->id));
        if ($session->members() === []) {
            return true;
        }
        $session->assignId($group->id);

        $users = [];
        foreach ($games as $game) {
            foreach ($game->players() as $player) {
                if ($player->userId !== null) {
                    $users[NameKey::of($player->name)] = $player->userId;
                }
            }
        }
        $codes = $this->repository->codes(array_values(array_unique($users)));
        $taken = [];
        foreach ($session->members() as $member) {
            $user = $users[NameKey::of($member->name)] ?? null;
            $code = $user === null ? null : $codes[$user] ?? null;
            if ($code !== null && isset($taken[$code])) {
                $code = null;
            }
            $member->assignId($this->repository->insertMember($group->id, $member->name, $code, source: 'derived'));
            if ($code !== null) {
                $taken[$code] = true;
            }
        }

        new LegacyGroupMapper(NameKey::of(...))->link($session, $games);
        $played = [];
        foreach ($games as $game) {
            foreach ($game->players() as $player) {
                if ($player->rosterMemberId !== null && $player->id !== null && ! HandResults::nobody($game, $player->vest)) {
                    $this->repository->linkPlayer($player->id, $player->rosterMemberId);
                    $played[$player->rosterMemberId][] = $game->code;
                }
            }
        }

        // The old drawer told two spellings of a name apart: their paid games are counted together, so that each pays
        // another game
        $paid = [];
        foreach ($session->payments() as $payment) {
            $memberId = (int) $payment->member->id;
            $paid[$memberId] = ($paid[$memberId] ?? 0) + max(0, $payment->games);
        }
        foreach ($paid as $memberId => $count) {
            $codes = array_slice($played[$memberId] ?? [], 0, $count);
            foreach ($codes as $code) {
                $this->repository->addPayment($memberId, $code);
            }
            for ($i = count($codes); $i < $count; $i++) {
                $this->repository->addPayment($memberId, null);
            }
        }

        return true;
    }

    /**
     * @return list<array<string,mixed>> The paid games the old drawer counted
     */
    private function payments(int $groupId): array {
        // From the row, not from the model cache: the old endpoint may have saved them a moment ago
        ModelRepository::clearInstances(GameGroup::class);
        $payments = [];
        foreach (GameGroup::get($groupId, $this->repository->legacyRow($groupId))->getMeta()['payment'] ?? [] as $payment) {
            $payments[] = $payment instanceof PlayerPayInfoDto ? $payment->jsonSerialize() : (array) $payment;
        }

        return $payments;
    }
}
