<?php

declare(strict_types=1);

namespace App\Groups\Application;

use App\Game\Infrastructure\DibiLoadSnapshots;
use App\Groups\Infrastructure\GroupRepository;
use Lsr\LgDomain\Game\Game;

/**
 * Links an imported game to its session group: the people by their vests and the teams by their colours, as they were
 * when the game was loaded. Names are never compared here. The import runs {@see self::forLoad()} and the writes of the
 * returned link in its own transaction.
 */
final readonly class GameLinks
{
    public function __construct(
        private SessionGroupsSwitch $switch,
        private GroupRepository     $repository,
        private GroupChanges        $changes,
    ) {
    }

    /**
     * @param array<string,mixed> $meta Of the load file, as the result file carries it
     */
    public function forLoad(array $meta): ?LoadLink {
        $loadId = DibiLoadSnapshots::loadId($meta);
        if ( ! $this->switch->enabled || $loadId === null) {
            return null;
        }
        $load = $this->repository->loads([$loadId])[$loadId] ?? null;
        if ($load === null) {
            return null;
        }
        /** @var array<int,int> $vests */
        $vests = json_decode((string) $load->vests, true, flags: JSON_THROW_ON_ERROR);
        /** @var array<int,int> $teams */
        $teams = json_decode((string) $load->teams, true, flags: JSON_THROW_ON_ERROR);

        return new LoadLink((int) $load->group_id, $vests, $teams, $load->queue_id === null ? null : (int) $load->queue_id);
    }

    /** Before the game is stored: the person on each vest */
    public function link(LoadLink $link, Game $game): void {
        $members = array_fill_keys(
            array_map(static fn ($member) => $member->id, $this->repository->members([$link->groupId])),
            true,
        );
        foreach ($game->players() as $player) {
            $memberId = $link->vests[$player->vest] ?? null;
            if ($memberId !== null && isset($members[$memberId])) {
                $player->rosterMemberId = $memberId;
            }
        }
    }

    /**
     * After the game is stored: the teams that played it.
     *
     * @return int The new revision of the group, for {@see GroupChanges::publish()} after the commit
     */
    public function stored(LoadLink $link, Game $game): int {
        $this->repository->lock($link->groupId);
        $teams = array_map(static fn ($team) => (int) $team->id, $this->repository->teams($link->groupId));
        foreach ($link->teams as $color => $teamId) {
            if ($game->team($color) !== null && in_array($teamId, $teams, true)) {
                $this->repository->playedAs($game->code, $color, $teamId);
            }
        }

        return $this->repository->touch($link->groupId);
    }

    public function publish(LoadLink $link, int $revision): void {
        $this->changes->publish($link->groupId, $revision);
    }
}
