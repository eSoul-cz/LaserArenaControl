<?php

declare(strict_types=1);

namespace App\Groups\Application;

use App\Core\Telemetry\Telemetry;
use App\Exceptions\GameModeNotFoundException;
use App\Game\Infrastructure\DibiLoadSnapshots;
use App\GameModels\Factory\GameModeFactory;
use App\Groups\Domain\NameKey;
use App\Groups\Infrastructure\GroupRepository;
use App\Groups\Infrastructure\MemberRow;
use Dibi\Exception as DibiException;
use Lsr\LgDomain\Game\Game;
use Throwable;

/**
 * Links games to the people and teams of session groups: at the load, who was put on which vest is recorded (never in the
 * console's file); at the import, the game is linked by those vests. Names are compared only when the game is loaded.
 * The game matters more than its group: a failure here is logged, a load goes on and an imported game is stored without
 * what failed.
 *
 * @phpstan-type FormRow array{vest:int,name:string,code:string|null,person:int|null,team:int|null}
 */
final readonly class GameLinks
{
    /** MariaDB's error of a transaction it rolled back to break a deadlock */
    private const int DEADLOCK = 1213;

    public function __construct(
        private SessionGroupsSwitch $switch,
        private GroupRepository     $repository,
        private GroupChanges        $changes,
        private People              $people,
    ) {
    }

    /**
     * After a game was loaded on a console: record its people and teams for the import. A name typed without a person
     * joins the group of the load. Nothing here stops a load: a failure is logged.
     *
     * @param array<string,mixed> $meta The meta data of the load file
     * @param array<string,mixed> $data The body of the load request
     */
    public function loaded(array $meta, array $data): void {
        if ( ! $this->switch->enabled) {
            return;
        }
        $loadId = DibiLoadSnapshots::loadId($meta);
        $groupId = $meta['group'] ?? null;
        if ($loadId === null || ! is_numeric($groupId) || (int) $groupId < 1) {
            return;
        }
        try {
            // The group of a tournament or a table becomes a session group only when somebody opens it
            $group = $this->repository->find((int) $groupId);
            if ($group === null || ( ! $group->adopted && in_array($group->id, $this->repository->heldGroups(), true))) {
                return;
            }
            $this->record($loadId, $group->id, $meta, $data);
        } catch (Throwable $e) {
            Telemetry::logger(LOG_DIR, 'groups')->exception($e);
        }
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
            /** @var array<int,list<int>> $teams */
            $teams = json_decode((string) $load->teams, true, flags: JSON_THROW_ON_ERROR);

            return new LoadLink((int) $load->group_id, $vests, $teams, $loadId);
        } catch (Throwable $e) {
            $this->failed($e);
            return null;
        }
    }

    /** Before a new game is stored: the person on each vest, of whatever group they are */
    public function link(LoadLink $link, Game $game): void {
        try {
            $groups = $this->repository->memberGroups(array_values($link->vests));
            foreach ($game->players() as $player) {
                $memberId = $link->vests[$player->vest] ?? null;
                if ($memberId !== null && isset($groups[$memberId])) {
                    $player->rosterMemberId = $memberId;
                }
            }
            // The groups of guests are locked before the game is stored too: their revision changes with it
            foreach (array_diff(array_unique($groups), [$link->groupId]) as $guest) {
                $this->repository->lock($guest);
            }
        } catch (Throwable $e) {
            $this->failed($e);
        }
    }

    /**
     * After a game is stored: the teams that played it, and a new revision of every group the game belongs to.
     *
     * @return array<int,int> Revision by group, for {@see self::publish()} after the commit
     */
    public function stored(Game $game, ?LoadLink $link): array {
        if ( ! $this->switch->enabled) {
            return [];
        }
        try {
            $members = [];
            foreach ($game->players() as $player) {
                if ($player->rosterMemberId !== null) {
                    $members[] = $player->rosterMemberId;
                }
            }
            $groups = $this->repository->sessionGroups($game->groupId, $members);
            if ($link !== null && in_array($link->groupId, $groups, true)) {
                $colors = [];
                foreach ($game->players() as $player) {
                    $colors[$player->vest] = $player->team?->color;
                }
                $teams = array_map(static fn ($team) => (int) $team->id, $this->repository->teams($link->groupId));
                foreach ($link->teamColors($colors) as $color => $teamId) {
                    if (in_array($teamId, $teams, true)) {
                        $this->repository->playedAs($game->code, $color, $teamId);
                    }
                }
            }
            // What was paid while the game ran is paid for this result
            if ($link?->loadId !== null) {
                $this->repository->paidAs($link->loadId, $game->code, array_values($link->vests));
            }
            $revisions = [];
            foreach ($groups as $groupId) {
                $revisions[$groupId] = $this->repository->touch($groupId);
            }

            return $revisions;
        } catch (Throwable $e) {
            $this->failed($e);
            return [];
        }
    }

    /** @param array<int,int> $revisions */
    public function publish(array $revisions): void {
        foreach ($revisions as $groupId => $revision) {
            $this->changes->publish($groupId, $revision);
        }
    }

    /**
     * @param array<string,mixed> $meta
     * @param array<string,mixed> $data
     */
    private function record(string $loadId, int $groupId, array $meta, array $data): void {
        $rows = self::rows($data, (array) ($meta['vests'] ?? []));
        $others = [];
        $this->changes->change($groupId, function () use ($loadId, $groupId, $rows, $data, &$others): void {
            $vests = $this->people($groupId, $rows);
            $others = array_diff($this->repository->memberGroups(array_values($vests)), [$groupId]);

            $active = [];
            foreach ($this->repository->teams($groupId) as $team) {
                if ($team->retired_at === null) {
                    $active[(int) $team->id] = true;
                }
            }
            $teams = [];
            // A solo game has no sides: the form may still name the teams its rows stood in
            $formTeams = is_array($data['team'] ?? null) && ! self::solo($data) ? $data['team'] : [];
            foreach ($rows as $row) {
                $teamId = $row['team'] === null ? null : $formTeams[$row['team']]['team'] ?? null;
                if (is_numeric($teamId) && isset($active[(int) $teamId])) {
                    $teams[(int) $teamId][] = $row['vest'];
                }
            }

            $queueId = null;
            if (is_numeric($data['groupQueue'] ?? null)) {
                $queueId = (int) $data['groupQueue'];
                $this->repository->loadQueued($groupId, $queueId, $loadId);
            }
            $this->repository->recordLoad($loadId, $groupId, $vests, $teams, $queueId);
        });
        // A person of another group on a vest: that group shows the game too
        foreach (array_unique($others) as $other) {
            $this->changes->publish($other, $this->repository->bump($other));
        }
    }

    /**
     * The person on each vest: the one the form named, else the group's person of the account, else of the typed name (who
     * has no other account), else a new one. Every account is given out before any name. Two rows of one name are two
     * people.
     *
     * @param list<FormRow> $rows
     *
     * @return array<int,int> Person by vest
     */
    private function people(int $groupId, array $rows): array {
        $vests = [];
        $known = $this->repository->memberGroups(array_values(array_filter(array_column($rows, 'person'))));
        foreach ($rows as $row) {
            if ($row['person'] !== null && isset($known[$row['person']]) && ! in_array($row['person'], $vests, true)) {
                $vests[$row['vest']] = $row['person'];
            }
        }
        $rows = array_values(
            array_filter($rows, static fn (array $row) => ! isset($vests[$row['vest']]) && NameKey::of($row['name']) !== ''),
        );
        $members = $this->repository->members([$groupId]);
        $free = static function (array $row) use (&$vests, $members): array {
            return array_filter(
                $members,
                static fn (MemberRow $member) => ! in_array($member->id, $vests, true)
                    && ($row['code'] === null || $member->code === null || $member->code === $row['code']),
            );
        };
        foreach ($rows as $row) {
            $member = $row['code'] === null
                ? null
                : array_find($free($row), static fn (MemberRow $member) => $member->code === $row['code']);
            if ($member !== null) {
                $vests[$row['vest']] = $member->id;
            }
        }
        // The whole name ("Karel 2"), then the name without what tells namesakes apart: the second "Karel" of a form is
        // the second Karel of the group, not a third one
        foreach ([static fn (MemberRow $member) => $member->displayName(), static fn (MemberRow $member) => $member->name] as $nameOf) {
            foreach ($rows as $row) {
                if (isset($vests[$row['vest']])) {
                    continue;
                }
                $key = NameKey::of($row['name']);
                $member = array_find($free($row), static fn (MemberRow $member) => NameKey::of($nameOf($member)) === $key);
                if ($member !== null) {
                    $vests[$row['vest']] = $member->id;
                }
            }
        }
        foreach ($rows as $row) {
            if (isset($vests[$row['vest']])) {
                continue;
            }
            // An account that somebody in the group has already, on another vest: this is somebody else
            $taken = $row['code'] !== null && array_any(
                $this->repository->members([$groupId]),
                static fn (MemberRow $other) => $other->code === $row['code'],
            );
            $vests[$row['vest']] = $this->people->add(
                $groupId,
                [
                    [
                        'name'          => mb_substr($row['name'], 0, 50),
                        'code'          => $taken ? null : $row['code'],
                        'label'         => null,
                        'stars'         => null,
                        'preferredVest' => null,
                        'teamId'        => null,
                        'addedBy'       => 'staff',
                    ],
                ],
                'new',
            )[0];
        }

        return $vests;
    }

    /** @param array<string,mixed> $data The body of the load request */
    private static function solo(array $data): bool {
        try {
            return GameModeFactory::getById((int) ($data['game-mode'] ?? 0))?->isSolo() ?? false;
        } catch (GameModeNotFoundException) {
            return false;
        }
    }

    /**
     * @param array<string,mixed> $data
     * @param array<array-key,mixed> $loaded The vests the console got
     *
     * @return list<FormRow>
     */
    private static function rows(array $data, array $loaded): array {
        $rows = [];
        foreach (is_array($data['player'] ?? null) ? $data['player'] : [] as $vest => $player) {
            if ( ! is_array($player) || ! in_array((int) $vest, $loaded, false)) {
                continue;
            }
            $code = is_string($player['code'] ?? null) ? trim($player['code']) : '';
            $rows[] = [
                'vest'   => (int) $vest,
                'name'   => is_string($player['name'] ?? null) ? trim($player['name']) : '',
                'code'   => $code === '' || mb_strlen($code) > 20 ? null : $code,
                'person' => is_numeric($player['person'] ?? null) ? (int) $player['person'] : null,
                'team'   => is_numeric($player['team'] ?? null) ? (int) $player['team'] : null,
            ];
        }

        return $rows;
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
