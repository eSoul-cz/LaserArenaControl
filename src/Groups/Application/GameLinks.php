<?php

declare(strict_types=1);

namespace App\Groups\Application;

use App\Core\Telemetry\Telemetry;
use App\Exceptions\GameModeNotFoundException;
use App\Game\Application\Edit\HandResults;
use App\Game\Infrastructure\DibiLoadSnapshots;
use App\GameModels\Factory\GameModeFactory;
use App\GameModels\Game\GameModes\AbstractMode;
use App\Groups\Domain\NameKey;
use App\Groups\Domain\TeamChange;
use App\Groups\Infrastructure\CurrentGame;
use App\Groups\Infrastructure\CurrentGames;
use App\Groups\Infrastructure\GroupRepository;
use App\Groups\Infrastructure\MemberRow;
use App\Models\System;
use App\Services\EventService;
use Closure;
use DateTimeImmutable;
use DateTimeInterface;
use Dibi\Exception as DibiException;
use Lsr\LgDomain\Game\Game;
use Lsr\LgDomain\Game\Player;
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
        private Teams               $teams,
        private CurrentGames        $current,
        private EventService        $events,
    ) {
    }

    /** How long a command of the console waits for a write of a group or a game that is running, seconds */
    private const int COMMAND_WAIT = 1;

    /**
     * After a game was loaded on a console: record its people and teams for the import. A name typed without a person
     * joins the group of the load. A prepared game that was loaded on the console before and never started goes back
     * into its line. Nothing here stops a load or keeps the form waiting for long: a failure is logged.
     *
     * @param System              $console The console of the load
     * @param array<string,mixed> $meta    The meta data of the load file
     * @param array<string,mixed> $data    The body of the load request
     */
    public function loaded(System $console, array $meta, array $data): void {
        if ( ! $this->switch->enabled) {
            return;
        }
        $loadId = DibiLoadSnapshots::loadId($meta);
        if ($loadId === null) {
            return;
        }
        // Known from now on, while the console has not written its file yet
        $this->beside(fn () => $this->current->loaded(self::sent($console, $loadId, $meta, $data)));
        $this->beside(function () use ($console, $loadId, $meta, $data): void {
            // On its own: a game of another group that cannot return does not keep this load from being recorded
            $this->backInLine((int) $console->id);
            $groupId = $meta['group'] ?? null;
            if ( ! is_numeric($groupId) || (int) $groupId < 1) {
                return;
            }
            // The group of a tournament or a table becomes a session group only when somebody opens it
            $group = $this->repository->find((int) $groupId);
            if ($group === null || ( ! $group->adopted && in_array($group->id, $this->repository->heldGroups(), true))) {
                return;
            }
            if ( ! $group->adopted) {
                $this->changes->adopt($group, self::COMMAND_WAIT);
            }
            $this->record($loadId, $group->id, $console, $meta, $data);
        });
    }

    /**
     * A stop was sent to the console, or the console says it stands by after it was armed: a game that did not start
     * will not be played. A failure is logged.
     *
     * @param int|null $armedSince Of a console that stands by again: when it turned armed; null is LAC's own stop
     */
    public function cancelled(int $system, ?int $armedSince = null): void {
        $ended = [];
        // Also without the session groups: the pages' clock asks whether the game was given up
        $this->beside(function () use ($system, $armedSince, &$ended): void {
            ['ended' => $ended, 'clock' => $clock] = $this->current->cancel(System::get($system)->type->value, $armedSince);
            if ($clock) {
                // As for a game that ended with nothing to save: the pages that follow the running game read it again
                $this->events->trigger('game-imported', ['count' => 0, 'empty' => true]);
            }
        });
        if ($this->switch->enabled) {
            // LAC's own stop brings back every game not heard to have started; a console's, those of what it gave up
            $this->beside(fn () => $this->backInLine($system, $armedSince === null ? null : $ended));
        }
    }

    /**
     * @param array<string,mixed> $meta Of a game on a console
     *
     * @return bool The game was given up before it started, so its time does not run
     * @throws Throwable
     */
    public function givenUp(array $meta, ?DateTimeInterface $start): bool {
        return $this->current->wasCancelled($meta, $start);
    }

    /**
     * The result of the load is stored: its game is on the console no more. A failure is logged.
     *
     * @param array<string,mixed> $meta Of the load file, as the result file carries it
     */
    public function imported(array $meta): void {
        $loadId = DibiLoadSnapshots::loadId($meta);
        if ($this->switch->enabled && $loadId !== null) {
            $this->beside(fn () => $this->current->ended($loadId));
        }
    }

    /**
     * A result file of the load says its game started: the prepared game is played, however late the file comes.
     *
     * @param array<string,mixed> $meta Of the load file, as the result file carries it
     */
    public function started(array $meta): void {
        $this->mark($meta, $this->repository->markStarted(...));
    }

    /**
     * The game of the load ended with nothing to save: the prepared game was not played.
     *
     * @param array<string,mixed> $meta Of the load file, as the result file carries it
     */
    public function notPlayed(array $meta): void {
        $this->imported($meta);
        $this->mark($meta, $this->repository->markNotPlayed(...));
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

            return new LoadLink(
                (int) $load->group_id,
                $vests,
                $teams,
                $loadId,
                $load->queue_id === null ? null : (int) $load->queue_id,
            );
        } catch (Throwable $e) {
            $this->failed($e);
            return null;
        }
    }

    /**
     * Before a game that may join the group is read: who is added to the group meanwhile (a tablet) is committed first
     * and seen by this transaction. A locking read takes no snapshot, so no other read may come before it.
     */
    public function hold(int $groupId): void {
        if ( ! $this->switch->enabled) {
            return;
        }
        try {
            $this->repository->lock($groupId);
        } catch (Throwable $e) {
            $this->failed($e);
        }
    }

    /**
     * A game given to a group by hand, from the game list: its players become the group's people by the rule of taking
     * a group over (an account, else a name, else a new person). The people of the group it leaves no longer play it,
     * and what they paid for it goes to who plays it now; guests of other groups stay. Inside the edit of the game, in
     * its transaction.
     *
     * @return array<int,int> Revision by group, for {@see self::publish()} after the commit
     * @throws Throwable
     */
    public function regrouped(Game $game, ?int $from): array {
        if ( ! $this->switch->enabled) {
            return [];
        }
        $to = $game->groupId;
        $members = array_values(array_filter(array_map(static fn (Player $player) => $player->rosterMemberId, $game->players())));
        $groups = array_unique([...$this->repository->sessionGroups($to, $members), ...$this->repository->sessionGroups($from, [])]);
        sort($groups);
        foreach ($groups as $groupId) {
            $this->repository->lock($groupId);
        }

        /** @var array<int,int> $left Person of the group the game leaves, by vest */
        $left = [];
        if ($from !== null && $from !== $to) {
            $owners = $this->repository->memberGroups($members);
            foreach ($game->players() as $player) {
                if ($player->rosterMemberId !== null && ($owners[$player->rosterMemberId] ?? null) === $from) {
                    $left[$player->vest] = $player->rosterMemberId;
                    // The game keeps this name: by it the game finds them when it comes back
                    $this->repository->rememberName($player->rosterMemberId, mb_substr(trim($player->name), 0, 50));
                    $player->rosterMemberId = null;
                }
            }
            $this->repository->forgetPlayedAs($game->code, $from);
        }
        if ($to !== null && in_array($to, $groups, true)) {
            // A game given by hand is an old one: its names may be ones its players had then
            $this->byName($to, $game, formerNames: true);
            foreach ($game->players() as $player) {
                if (isset($left[$player->vest]) && $player->rosterMemberId !== null) {
                    $this->repository->movePayment($left[$player->vest], $player->rosterMemberId, $game->code);
                }
            }
        }

        $revisions = [];
        foreach ($groups as $groupId) {
            $revisions[$groupId] = $this->repository->touch($groupId);
        }

        return $revisions;
    }

    /**
     * A stored game was edited: a new revision of the groups it was a game of and of those it is one now, so that what
     * is made of their games (the message to LaserLiga) is made again. Inside the edit of the game, in its transaction.
     *
     * @param int|null  $from    The group of the game before the edit
     * @param list<int> $members The people on its vests before the edit
     */
    public function edited(Game $game, ?int $from, array $members): void {
        if ( ! $this->switch->enabled) {
            return;
        }
        $groups = [];
        if ($from !== null || $members !== []) {
            $groups = $this->repository->sessionGroups($from, $members);
        }
        $after = self::onVests($game);
        if ($game->groupId !== null || $after !== []) {
            $groups = array_unique([...$groups, ...$this->repository->sessionGroups($game->groupId, $after)]);
        }
        sort($groups);
        foreach ($groups as $groupId) {
            $this->repository->bump($groupId);
        }
    }

    /** @return list<int> The people of session groups on the vests of the game */
    public static function onVests(Game $game): array {
        return array_values(array_filter(array_map(static fn (Player $player) => $player->rosterMemberId, $game->players())));
    }

    /**
     * Before a new game of a session group is stored that no load of LAC says who played: its players by their names.
     */
    public function named(int $groupId, Game $game): void {
        if ( ! $this->switch->enabled) {
            return;
        }
        try {
            if ($this->repository->lock($groupId) && $this->repository->sessionGroups($groupId, []) !== []) {
                $this->byName($groupId, $game);
            }
        } catch (Throwable $e) {
            $this->failed($e);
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
            // Played: it never comes back into the line, however late its result comes
            if ($link?->queueId !== null) {
                $this->repository->deleteQueue($link->queueId);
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
    private function record(string $loadId, int $groupId, System $console, array $meta, array $data): void {
        $rows = self::rows($data, (array) ($meta['vests'] ?? []));
        $others = [];
        $this->changes->write($groupId, function () use ($loadId, $groupId, $console, $rows, $data, &$others): void {
            $vests = $this->people($groupId, $rows);
            $others = array_diff($this->repository->memberGroups(array_values($vests)), [$groupId]);
            $teams = $this->sideTeams(
                $groupId,
                $rows,
                $vests,
                // A solo game has no sides: the form may still name the teams its rows stood in
                is_array($data['team'] ?? null) && ! self::solo($data) ? $data['team'] : [],
                $console->type->value,
            );

            // A prepared game of another group stays where it is: the group was changed after the game was chosen
            $queueId = is_numeric($data['groupQueue'] ?? null) ? (int) $data['groupQueue'] : null;
            if ($queueId !== null && ! $this->repository->loadQueued($groupId, $queueId, $loadId, (int) $console->id)) {
                $queueId = null;
            }
            $this->repository->recordLoad($loadId, $groupId, $vests, $teams, $queueId);
        });
        // A person of another group on a vest: that group shows the game too
        foreach (array_unique($others) as $other) {
            $this->changes->publish($other, $this->repository->bump($other));
        }
    }

    /**
     * The teams that play the sides the form names a team for, by {@see TeamChange::side()}: a team with a few others is
     * from now on the people on the side (a new team that continues it once it played).
     *
     * @param list<FormRow>   $rows
     * @param array<int,int>  $vests     Person by vest
     * @param array<mixed>    $formTeams By colour
     * @param string          $system    Of the console: what it had loaded is replaced by this load
     *
     * @return array<int,list<int>> Vests by team
     */
    private function sideTeams(int $groupId, array $rows, array $vests, array $formTeams, string $system): array {
        $sides = [];
        foreach ($rows as $row) {
            if ($row['team'] !== null && is_numeric($formTeams[$row['team']]['team'] ?? null)) {
                $sides[$row['team']][] = $row['vest'];
            }
        }
        if ($sides === []) {
            return [];
        }
        $active = $successors = [];
        foreach ($this->repository->teams($groupId) as $team) {
            if ($team->retired_at === null) {
                $active[(int) $team->id] = true;
            }
            if ($team->continues_team_id !== null) {
                $successors[(int) $team->continues_team_id] = (int) $team->id;
            }
        }
        $teamPeople = $this->repository->teamPeople($groupId);
        $group = [];
        $paused = [];
        foreach ($this->repository->members([$groupId]) as $member) {
            $group[] = $member->id;
            if ($member->paused) {
                $paused[] = $member->id;
            }
        }
        // Paused people stay in their team, unless they play in this game, maybe for the other side
        $paused = array_values(array_diff($paused, $vests));
        $claims = [];
        foreach ($sides as $color => $sideVests) {
            $teamId = (int) $formTeams[$color]['team'];
            // The form may still hold a team that an earlier load gave a successor
            while ( ! isset($active[$teamId]) && isset($successors[$teamId])) {
                $teamId = $successors[$teamId];
            }
            if ( ! isset($active[$teamId])) {
                continue;
            }
            $people = array_values(array_intersect_key($vests, array_flip($sideVests)));
            $after = TeamChange::side($teamPeople[$teamId] ?? [], $people, $group, $paused);
            $own = count(array_intersect($people, $teamPeople[$teamId] ?? []));
            // Named for two sides, a team is the one with more of its people
            if ($after !== null && $own > ($claims[$teamId]['own'] ?? 0)) {
                $claims[$teamId] = ['own' => $own, 'vests' => $sideVests, 'people' => $after];
            }
        }
        $wanted = [];
        foreach ($claims as $teamId => $claim) {
            if ($claim['people'] !== ($teamPeople[$teamId] ?? [])) {
                $wanted[$teamId] = $claim['people'];
            }
        }
        $replaced = $wanted === [] ? [] : $this->teams->move($groupId, $wanted, reloaded: $system);
        $teams = [];
        foreach ($claims as $teamId => $claim) {
            $teams[$replaced[$teamId] ?? $teamId] = $claim['vests'];
        }

        return $teams;
    }

    /**
     * Group work a command of the console waits for: a lock somebody holds is given up on after a second, and no failure
     * of it reaches the command.
     *
     * @param Closure(): void $work
     */
    private function beside(Closure $work): void {
        try {
            $this->repository->waitingAtMost(self::COMMAND_WAIT, $work);
        } catch (Throwable $e) {
            Telemetry::logger(LOG_DIR, 'groups')->exception($e);
        }
    }

    /** Put the games waiting on the console back into their lines and tell the windows */
    /** @param list<string>|null $loads Only the games of these loads */
    private function backInLine(int $system, ?array $loads = null): void {
        try {
            foreach ($this->repository->backInLine($system, $loads) as $groupId) {
                $this->changes->publish($groupId, $this->repository->bump($groupId));
            }
        } catch (Throwable $e) {
            Telemetry::logger(LOG_DIR, 'groups')->exception($e);
        }
    }

    /**
     * @param array<string,mixed>       $meta
     * @param Closure(int,string): bool $write On the prepared game of the load
     */
    private function mark(array $meta, Closure $write): void {
        $loadId = DibiLoadSnapshots::loadId($meta);
        if ( ! $this->switch->enabled || $loadId === null) {
            return;
        }
        try {
            $load = $this->repository->loads([$loadId])[$loadId] ?? null;
            if ($load !== null && $load->queue_id !== null && $write((int) $load->queue_id, $loadId)) {
                $this->changes->publish((int) $load->group_id, $this->repository->bump((int) $load->group_id));
            }
        } catch (Throwable $e) {
            Telemetry::logger(LOG_DIR, 'groups')->exception($e);
        }
    }

    /**
     * Who is nobody's yet becomes a person of the group, by the account, else by the name. A result the staff gave to
     * nobody keeps the name, and stays nobody's.
     *
     * @param bool $formerNames The names of the game may be old ones, see {@see self::people()}
     */
    private function byName(int $groupId, Game $game, bool $formerNames = false): void {
        $players = array_values(array_filter(
            $game->players(),
            static fn (Player $player) => trim($player->name) !== ''
                && ($player->rosterMemberId !== null || ! HandResults::nobody($game, $player->vest)),
        ));
        $codes = $this->repository->codes(array_values(array_filter(array_map(static fn (Player $player) => $player->userId, $players))));
        $vests = $this->people($groupId, array_map(
            static fn (Player $player) => [
                'vest'   => $player->vest,
                'name'   => mb_substr(trim($player->name), 0, 50),
                'code'   => $player->userId === null ? null : $codes[$player->userId] ?? null,
                'person' => $player->rosterMemberId,
                'team'   => null,
            ],
            $players,
        ), $formerNames);
        foreach ($players as $player) {
            $player->rosterMemberId ??= $vests[$player->vest] ?? null;
        }
    }

    /**
     * The person on each vest: the one the form named, else the group's person of the account, else of the typed name (who
     * has no other account), else a new one. Every account is given out before any name. Two rows of one name are two
     * people.
     *
     * With former names, a name also finds the one person who played under it before: renamed since, or merged into
     * another. A name two people have had finds neither this way.
     *
     * @param list<FormRow> $rows
     *
     * @return array<int,int> Person by vest
     */
    private function people(int $groupId, array $rows, bool $formerNames = false): array {
        $vests = [];
        $known = $this->repository->memberGroups(array_values(array_filter(array_column($rows, 'person'))));
        foreach ($rows as $row) {
            if ($row['person'] !== null && isset($known[$row['person']]) && ! in_array($row['person'], $vests, true)) {
                $vests[$row['vest']] = $row['person'];
            }
        }
        $members = $this->repository->members([$groupId]);
        $this->keepAccounts($rows, $vests, $members);
        $rows = array_values(
            array_filter($rows, static fn (array $row) => ! isset($vests[$row['vest']]) && NameKey::of($row['name']) !== ''),
        );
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
        $former = $formerNames && $rows !== [] ? $this->playedUnder($groupId) : [];
        // The whole name ("Karel 2"), then a former one, then the name without what tells namesakes apart: the second
        // "Karel" of a form is the second Karel of the group, not a third one
        $passes = [
            static fn (MemberRow $member, string $key) => NameKey::of($member->displayName()) === $key,
            static fn (MemberRow $member, string $key) => ($former[$key] ?? null) === [$member->id => true],
            static fn (MemberRow $member, string $key) => NameKey::of($member->name) === $key,
        ];
        foreach ($passes as $goesBy) {
            foreach ($rows as $row) {
                if (isset($vests[$row['vest']])) {
                    continue;
                }
                $key = NameKey::of($row['name']);
                $member = array_find($free($row), static fn (MemberRow $member) => $goesBy($member, $key));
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

    /**
     * @return array<string,array<int,true>> Who of the group has played under each name
     */
    private function playedUnder(int $groupId): array {
        $names = [];
        foreach ($this->repository->playedNames($groupId) as [$memberId, $name]) {
            $names[NameKey::of($name)][$memberId] = true;
        }

        return $names;
    }

    /**
     * An account picked for the vest of a person who has none is theirs from now on, unless somebody else in the group
     * has it.
     *
     * @param list<FormRow>   $rows
     * @param array<int,int>  $vests   Person by vest, the chosen ones
     * @param list<MemberRow> $members Of the group
     */
    private function keepAccounts(array $rows, array $vests, array $members): void {
        $codes = $without = [];
        foreach ($members as $member) {
            if ($member->code === null) {
                $without[$member->id] = true;
            } else {
                $codes[$member->code] = true;
            }
        }
        foreach ($rows as $row) {
            $person = $vests[$row['vest']] ?? null;
            if ($row['code'] !== null && $person !== null && isset($without[$person]) && ! isset($codes[$row['code']])) {
                $this->repository->updateMember($person, ['code' => $row['code']], []);
                unset($without[$person]);
                $codes[$row['code']] = true;
            }
        }
    }

    /** @param array<string,mixed> $data The body of the load request */
    private static function solo(array $data): bool {
        return self::mode($data)?->isSolo() ?? false;
    }

    /** @param array<string,mixed> $data */
    private static function mode(array $data): ?AbstractMode {
        try {
            return GameModeFactory::getById((int) ($data['game-mode'] ?? 0));
        } catch (GameModeNotFoundException) {
            return null;
        }
    }

    /**
     * The load as the console's file will tell of it.
     *
     * @param array<string,mixed> $meta
     * @param array<string,mixed> $data
     */
    private static function sent(System $console, string $loadId, array $meta, array $data): CurrentGame {
        $solo = self::solo($data);
        $players = [];
        foreach (self::rows($data, (array) ($meta['vests'] ?? [])) as $row) {
            $players[] = ['vest' => $row['vest'], 'name' => $row['name'], 'color' => $row['team'], 'code' => $row['code']];
        }
        $teams = [];
        foreach ($solo || ! is_array($data['team'] ?? null) ? [] : $data['team'] as $color => $team) {
            if (is_array($team) && is_string($team['name'] ?? null)) {
                $teams[(int) $color] = $team['name'];
            }
        }
        $group = $meta['group'] ?? null;

        return new CurrentGame(
            $console->type->value . '-loaded',
            $console->type->value,
            'loaded',
            null,
            new DateTimeImmutable('@' . (int) $meta['loadTime']),
            self::mode($data)?->getName() ?? '',
            $solo,
            is_numeric($group) && (int) $group > 0 ? (int) $group : null,
            $loadId,
            $players,
            $teams,
        );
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
