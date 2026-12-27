<?php

declare(strict_types=1);

namespace App\Groups\Application;

use App\Core\Telemetry\Telemetry;
use App\Game\Infrastructure\DibiLoadSnapshots;
use App\Groups\Infrastructure\GroupRepository;
use Dibi\Exception as DibiException;
use Lsr\LgDomain\Game\Game;
use Throwable;

/**
 * Links an imported game to its session group: the people by their vests and the teams by their colours, as they were
 * when the game was loaded. Names are never compared here. The import runs {@see self::forLoad()} and the writes of the
 * returned link in its own transaction. The game matters more than its group: a failure here is logged and the game is
 * stored without what failed.
 */
final readonly class GameLinks
{
    /** MariaDB's error of a transaction it rolled back to break a deadlock */
    private const int DEADLOCK = 1213;

    public function __construct(
        private SessionGroupsSwitch $switch,
        private GroupRepository     $repository,
        private GroupChanges        $changes,
    ) {
    }

    /**
     * Also locks the group of the load: the import calls it first, so that it takes that lock before it reads or writes
     * anything, as every write of a group does.
     *
     * @param array<string,mixed> $meta Of the load file, as the result file carries it
     */
    public function forLoad(array $meta): ?LoadLink {
        $loadId = DibiLoadSnapshots::loadId($meta);
        if ( ! $this->switch->enabled || $loadId === null) {
            return null;
        }
        try {
            $load = $this->repository->loads([$loadId])[$loadId] ?? null;
            // The group may have been deleted meanwhile
            if ($load === null || ! $this->repository->lock((int) $load->group_id)) {
                return null;
            }
            /** @var array<int,int> $vests */
            $vests = json_decode((string) $load->vests, true, flags: JSON_THROW_ON_ERROR);
            /** @var array<int,int> $teams */
            $teams = json_decode((string) $load->teams, true, flags: JSON_THROW_ON_ERROR);

            return new LoadLink((int) $load->group_id, $vests, $teams);
        } catch (Throwable $e) {
            $this->failed($e);
            return null;
        }
    }

    /** Before the game is stored: the person on each vest */
    public function link(LoadLink $link, Game $game): void {
        try {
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
        } catch (Throwable $e) {
            $this->failed($e);
        }
    }

    /**
     * After the game is stored: the teams that played it.
     *
     * @return int|null The new revision of the group, for {@see GroupChanges::publish()} after the commit
     */
    public function stored(LoadLink $link, Game $game): ?int {
        try {
            $teams = array_map(static fn ($team) => (int) $team->id, $this->repository->teams($link->groupId));
            foreach ($link->teams as $color => $teamId) {
                if ($game->team($color) !== null && in_array($teamId, $teams, true)) {
                    $this->repository->playedAs($game->code, $color, $teamId);
                }
            }

            return $this->repository->touch($link->groupId);
        } catch (Throwable $e) {
            $this->failed($e);
            return null;
        }
    }

    public function publish(LoadLink $link, int $revision): void {
        $this->changes->publish($link->groupId, $revision);
    }

    /**
     * @throws Throwable After a deadlock: the database gave the whole transaction up, the game with it
     */
    private function failed(Throwable $e): void {
        if ($e instanceof DibiException && $e->getCode() === self::DEADLOCK) {
            throw $e;
        }
        Telemetry::logger(LOG_DIR, 'groups')->exception($e);
    }
}
