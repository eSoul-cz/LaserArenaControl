<?php

declare(strict_types=1);

namespace App\Groups\Application;

use App\Game\Application\Query\GameFilter;
use App\Game\Application\View\GameViews;
use App\Game\Application\View\TeamView;
use App\GameModels\Factory\GameModeFactory;
use App\Groups\Application\View\GamePlayer;
use App\Groups\Application\View\GroupDetail;
use App\Groups\Application\View\GroupGame;
use App\Groups\Application\View\GroupSummary;
use App\Groups\Application\View\Payment;
use App\Groups\Application\View\Person;
use App\Groups\Application\View\QueuedGame;
use App\Groups\Application\View\Side;
use App\Groups\Application\View\Suggested;
use App\Groups\Application\View\Team;
use App\Groups\Domain\NameKey;
use App\Groups\Domain\NextPair;
use App\Groups\Domain\NextPairTeam;
use App\Groups\Domain\Owed;
use App\Groups\Domain\PaymentAccount;
use App\Groups\Domain\Rotation;
use App\Groups\Domain\SimilarNames;
use App\Groups\Domain\Strength;
use App\Groups\Domain\StrengthPerson;
use App\Groups\Infrastructure\CurrentGame;
use App\Groups\Infrastructure\CurrentGames;
use App\Groups\Infrastructure\GroupRepository;
use App\Groups\Infrastructure\GroupRow;
use App\Groups\Infrastructure\MemberRow;
use App\Models\System;
use DateTimeInterface;
use Dibi\Row;
use Lsr\Lg\Results\Enums\GameModeType;
use Lsr\Orm\Exceptions\ModelNotFoundException;

/**
 * What the drawer shows of groups. Both the list and a group cost a number of queries that does not grow with their
 * people and games.
 *
 * @phpstan-type Current array{game:CurrentGame,group:int|null,vests:array<int,int>,teams:array<int,int>}
 *                       `teams` is the team by colour
 * @phpstan-type QueueSide array{color:int,teamId:int|null,people:list<int>}
 */
final readonly class GroupDetails
{
    public const int PAGE = 30;

    public function __construct(
        private GroupRepository $repository,
        private CurrentGames    $current,
        private PhoneSetup      $phone,
        private GameViews       $views,
    ) {
    }

    /**
     * @return array{groups:list<GroupSummary>,more:bool}
     */
    public function list(bool $active, string $search, int $page): array {
        $rows = $this->repository->page($active, $search, self::PAGE + 1, self::PAGE * $page);
        $more = count($rows) > self::PAGE;
        $rows = array_slice($rows, 0, self::PAGE);
        $ids = array_map(static fn (GroupRow $row) => $row->id, $rows);

        $members = [];
        $memberIds = [];
        foreach ($this->repository->members($ids) as $member) {
            $members[$member->groupId][] = $member;
            $memberIds[] = $member->id;
        }
        $memberGames = $this->repository->memberGames($memberIds);
        $groupGames = $this->repository->groupGames($ids);
        $payments = $this->repository->payments($memberIds);
        $current = $rows === [] ? [] : $this->currentGames();

        $groups = [];
        foreach ($rows as $row) {
            $games = [];
            foreach ($groupGames[$row->id] ?? [] as $game) {
                $games[$game['code']] = ['system' => $game['system'], 'start' => $game['start']];
            }
            foreach ($members[$row->id] ?? [] as $member) {
                foreach ($memberGames[$member->id] ?? [] as $game) {
                    $games[$game['code']] = ['system' => $game['system'], 'start' => $game['start']];
                }
            }
            $own = array_map(static fn (MemberRow $member) => $member->id, $members[$row->id] ?? []);
            $playing = $this->ofGroup($current, $row->id, $own, $games);
            [$running] = self::runningPayments($playing);
            $unpaid = 0;
            foreach ($members[$row->id] ?? [] as $member) {
                $finished = array_column($memberGames[$member->id] ?? [], 'code');
                $account = new PaymentAccount($member->id, $finished, $running[$member->id] ?? [], $payments[$member->id] ?? [], $member->free);
                $unpaid += Owed::of($account)->owed === [] ? 0 : 1;
            }
            $groups[] = new GroupSummary(
                $row->id,
                $row->name,
                $row->active ? 'active' : 'archived',
                count($members[$row->id] ?? []),
                count($games),
                $unpaid,
                $playing !== [],
                $row->lastActivity?->format(DateTimeInterface::ATOM),
                $row->resultsHidden,
            );
        }

        return ['groups' => $groups, 'more' => $more];
    }

    /**
     * @throws GroupError When there is no such session group
     */
    /** Whether the group is a session group already */
    public function taken(int $groupId): bool {
        return $this->repository->find($groupId)?->adopted === true;
    }

    public function detail(int $groupId): GroupDetail {
        $row = $this->repository->find($groupId);
        if ($row === null || ! $row->adopted) {
            throw GroupError::notFound();
        }

        $members = [];
        foreach ($this->repository->members([$groupId]) as $member) {
            $members[$member->id] = $member;
        }
        $memberIds = array_keys($members);
        $teamRows = $this->repository->teams($groupId);
        $teamPeople = $this->repository->teamPeople($groupId);
        $distinct = $this->repository->distinctPairs($groupId);
        $memberGames = $this->repository->memberGames($memberIds);
        $payments = $this->repository->payments($memberIds);
        $ratings = $this->repository->ratings(
            array_values(array_filter(array_map(static fn (MemberRow $member) => $member->code, $members))),
        );
        $gameRows = $this->repository->games($groupId, $memberIds);
        $gameIds = array_map(static fn (Row $game): int => (int) $game->id, $gameRows);
        $players = $this->repository->players($gameIds);
        $sides = $this->repository->gameTeams($gameIds);
        $teamGames = $this->repository->teamGames(
            $groupId,
            array_map(static fn (Row $game): string => (string) $game->code, $gameRows),
        );
        $queueRows = $this->repository->queue([$groupId]);

        $played = [];
        foreach ($gameRows as $game) {
            $played[(string) $game->code] = ['system' => (string) $game->system, 'start' => $game->start];
        }
        $current = $this->ofGroup($this->currentGames(), $groupId, $memberIds, $played);

        // The people of every game, oldest first, for the turns
        $turns = [];
        // Of the games that were or are being played: a round is made of these, and the last game of each is among them
        $begun = [];
        /** @var array{people:array<int,DateTimeInterface>,teams:array<int,DateTimeInterface>} $last Start of the last one */
        $last = ['people' => [], 'teams' => []];
        $games = [];
        /** @var array<string,string> $modes Names by system, number and the console's code */
        $modes = [];
        foreach ($gameRows as $number => $game) {
            $id = (int) $game->id;
            $solo = $game->game_type === 'SOLO';
            $gamePlayers = [];
            $otherGroups = [];
            $people = [];
            if ($game->group_id !== null && (int) $game->group_id !== $groupId) {
                $otherGroups[(int) $game->group_id] = true;
            }
            foreach ($players[$id] ?? [] as $player) {
                $personId = null;
                if ($player->roster_member_id !== null && isset($members[(int) $player->roster_member_id])) {
                    $personId = (int) $player->roster_member_id;
                    $people[] = $personId;
                } elseif ($player->member_group !== null && (int) $player->member_group !== $groupId) {
                    $otherGroups[(int) $player->member_group] = true;
                }
                $gamePlayers[] = new GamePlayer(
                    (int) $player->vest,
                    (string) $player->name,
                    $personId,
                    (int) ($player->color ?? 0),
                    (int) $player->score,
                    (int) $player->skill,
                    (int) $player->position,
                );
            }
            $turns[] = $people;
            $begun[] = $people;
            if ($game->start !== null) {
                $last['people'] = self::latest($last['people'], $people, $game->start);
                $last['teams'] = self::latest($last['teams'], array_values($teamGames[(string) $game->code] ?? []), $game->start);
            }
            $games[] = new GroupGame(
                (string) $game->code,
                $number + 1,
                $game->start?->format(DateTimeInterface::ATOM),
                'finished',
                $modes[$game->system . '|' . $game->mode_id . '|' . $game->mode_name] ??= self::modeName($game),
                $solo,
                $solo ? [] : array_map(
                    static fn (Row $side): Side => new Side(
                        (int) ($side->color ?? 0),
                        (string) ($side->name ?? ''),
                        $teamGames[(string) $game->code][(int) ($side->color ?? 0)] ?? null,
                        (int) $side->score,
                        (int) $side->position,
                    ),
                    $sides[$id] ?? [],
                ),
                $gamePlayers,
                array_keys($otherGroups),
            );
        }

        // Running games are paid by their loads, shown by the codes of their consoles
        [$running, $loads] = self::runningPayments($current);
        $shown = array_flip($loads);
        $playing = [];
        foreach ($current as $entry) {
            $game = $entry['game'];
            $people = [];
            $gamePlayers = [];
            foreach ($game->players as $player) {
                $personId = $entry['vests'][$player['vest']] ?? null;
                $personId = $personId !== null && isset($members[$personId]) ? $personId : null;
                if ($personId !== null) {
                    $people[] = $personId;
                    $playing[$personId] = true;
                }
                $gamePlayers[] = new GamePlayer(
                    $player['vest'],
                    $player['name'],
                    $personId,
                    $player['color'] ?? 0,
                    null,
                    null,
                    null,
                );
            }
            $gameSides = [];
            foreach ($game->solo ? [] : $game->teams as $color => $name) {
                $gameSides[] = new Side($color, $name, $entry['teams'][$color] ?? null, null, null);
            }
            $turns[] = $people;
            // A loaded game is only prepared: it counts for the order of the turns, not for the rounds
            if ($game->state === 'playing') {
                $begun[] = $people;
                if ($game->start !== null) {
                    $last['people'] = self::latest($last['people'], $people, $game->start);
                    $last['teams'] = self::latest($last['teams'], array_values($entry['teams']), $game->start);
                }
            }
            $games[] = new GroupGame(
                $game->code,
                count($games) + 1,
                $game->start?->format(DateTimeInterface::ATOM),
                $game->state,
                $game->mode,
                $game->solo,
                $gameSides,
                $gamePlayers,
                $entry['group'] !== null && $entry['group'] !== $groupId ? [$entry['group']] : [],
            );
        }

        $activeTeams = [];
        foreach ($teamRows as $team) {
            if ($team->retired_at === null) {
                $activeTeams[(int) $team->id] = $teamPeople[(int) $team->id] ?? [];
            }
        }
        $teamOf = [];
        foreach ($activeTeams as $teamId => $people) {
            foreach ($people as $personId) {
                $teamOf[$personId] = $teamId;
            }
        }

        $queue = [];
        $queued = [];
        foreach ($queueRows as $item) {
            /** @var list<QueueSide> $itemSides */
            $itemSides = json_decode((string) $item->sides, true, flags: JSON_THROW_ON_ERROR);
            $people = [];
            foreach ($itemSides as &$side) {
                if ($side['teamId'] !== null && isset($activeTeams[$side['teamId']])) {
                    $side['people'] = $activeTeams[$side['teamId']];
                }
                array_push($people, ...$side['people']);
            }
            unset($side);
            foreach (array_unique($people) as $personId) {
                $queued[$personId] = ($queued[$personId] ?? 0) + 1;
            }
            $turns[] = $people;
            $queue[] = new QueuedGame(
                (int) $item->id,
                (int) $item->sort,
                (string) $item->origin,
                (string) $item->added_by,
                (bool) $item->solo,
                $itemSides,
            );
        }

        $strengthInput = [];
        $averages = [];
        $names = [];
        /** @var array<int,true> $rated Whose strength rests on something */
        $rated = [];
        foreach ($members as $id => $member) {
            $skills = array_column($memberGames[$id] ?? [], 'skill');
            if ($member->stars !== null || $skills !== [] || ($member->code !== null && isset($ratings[$member->code]))) {
                $rated[$id] = true;
            }
            $averages[$id] = $skills === [] ? null : array_sum($skills) / count($skills);
            $names[$id] = $member->displayName();
            $strengthInput[] = new StrengthPerson(
                $id,
                $member->code === null || ! isset($ratings[$member->code]) ? null : (float) $ratings[$member->code],
                $member->stars,
                $averages[$id],
                count($skills),
            );
        }
        $strength = Strength::of($strengthInput);
        // Two who played one game, stand in one team or in one prepared game are certainly two
        $together = [...$turns, ...array_values($teamPeople)];
        $similar = [];
        foreach (SimilarNames::among($names, $distinct, self::namesakes($members)) as $id => $others) {
            $others = array_values(array_filter(
                $others,
                static fn (int $other): bool => array_find(
                    $together,
                    static fn (array $people): bool => in_array($id, $people, true) && in_array($other, $people, true),
                ) === null,
            ));
            if ($others !== []) {
                $similar[$id] = $others;
            }
        }
        // Who is next counts what is prepared too; the rounds that are told count what was played
        $rotation = Rotation::state($memberIds, $turns);
        $rounds = Rotation::state($memberIds, $begun);

        $persons = [];
        $paid = [];
        $unpaid = 0;
        foreach ($members as $id => $member) {
            $standing = Owed::of(new PaymentAccount(
                $id,
                array_column($memberGames[$id] ?? [], 'code'),
                $running[$id] ?? [],
                $payments[$id] ?? [],
                $member->free,
            ));
            $unpaid += $standing->owed === [] ? 0 : 1;
            foreach ($standing->paid as $code) {
                $paid[] = new Payment($id, $shown[$code] ?? $code);
            }
            for ($i = 0; $i < $standing->prepaid; $i++) {
                $paid[] = new Payment($id, null);
            }
            $persons[] = new Person(
                $id,
                $member->name,
                $member->label,
                $member->displayName(),
                $member->code,
                $member->stars,
                $member->preferredVest,
                $member->paused,
                $member->free,
                $teamOf[$id] ?? null,
                $member->addedBy,
                count($memberGames[$id] ?? []),
                $queued[$id] ?? 0,
                isset($playing[$id]),
                $averages[$id],
                $strength[$id] ?? 0.0,
                $rotation->onTurn($id),
                $rounds->rounds[$id] ?? null,
                ($last['people'][$id] ?? null)?->format(DateTimeInterface::ATOM),
                count($standing->owed),
                $standing->prepaid,
                $similar[$id] ?? [],
            );
        }

        $playing = self::teamsOf($current);
        $teams = [];
        foreach ($teamRows as $team) {
            $teamId = (int) $team->id;
            $people = $teamPeople[$teamId] ?? [];
            $teams[] = new Team(
                $teamId,
                (string) $team->name,
                (int) $team->color,
                $people,
                $team->paused_at !== null,
                $team->fixed_at !== null || isset($playing[$teamId]),
                $team->retired_at !== null,
                $team->continues_team_id === null ? null : (int) $team->continues_team_id,
                (int) $team->games,
                array_sum(array_map(static fn (int $id): float => $strength[$id] ?? 0.0, $people)),
                array_any($people, static fn (int $id): bool => isset($rated[$id])),
                (int) $team->sort,
                ($last['teams'][$teamId] ?? null)?->format(DateTimeInterface::ATOM),
            );
        }

        return new GroupDetail(
            $row->id,
            $row->name,
            $row->active ? 'active' : 'archived',
            count($members),
            count($gameRows),
            $unpaid,
            $current !== [],
            $row->lastActivity?->format(DateTimeInterface::ATOM),
            $row->resultsHidden,
            $row->revision,
            $persons,
            $teams,
            $games,
            $queue,
            $paid,
            $this->suggest($row, $persons, $teamRows, $teamPeople, $gameRows, $games, $queue),
            ['round' => $rounds->round],
            GroupRanking::of($groupId, $members, $teamRows, $teamPeople, $gameRows, $players, $sides, $teamGames, $this->winners($gameRows)),
            $this->phone->available(),
        );
    }

    /**
     * @param array<int,DateTimeInterface> $last
     * @param array<int>                   $ids  Who played a game that started then
     *
     * @return array<int,DateTimeInterface>
     */
    private static function latest(array $last, array $ids, DateTimeInterface $start): array {
        foreach ($ids as $id) {
            if ( ! isset($last[$id]) || $last[$id] < $start) {
                $last[$id] = $start;
            }
        }

        return $last;
    }

    /**
     * Who came by phone under a name the group had already: two children, or the same one twice.
     *
     * @param array<int,MemberRow> $members
     *
     * @return list<array{int,int}>
     */
    private static function namesakes(array $members): array {
        $pairs = [];
        foreach ($members as $id => $member) {
            if ($member->addedBy !== 'phone' || ! ctype_digit((string) $member->label)) {
                continue;
            }
            $name = NameKey::of($member->name);
            foreach ($members as $other => $namesake) {
                if ($other !== $id && NameKey::of($namesake->name) === $name) {
                    $pairs[] = [$id, $other];
                }
            }
        }

        return $pairs;
    }

    /**
     * Who should play next, of the teams of the group.
     *
     * @param list<Person>              $persons
     * @param list<Row>                 $teamRows
     * @param array<int,list<int>>      $teamPeople
     * @param list<Row>                 $gameRows   The stored games
     * @param list<GroupGame>           $games      The stored and current ones
     * @param list<QueuedGame>          $queue
     */
    private function suggest(
        GroupRow $group,
        array    $persons,
        array    $teamRows,
        array    $teamPeople,
        array    $gameRows,
        array    $games,
        array    $queue,
    ): ?Suggested {
        // A team that continues another has met whom that one met
        $continued = [];
        foreach ($teamRows as $team) {
            if ($team->continues_team_id !== null) {
                $continued[(int) $team->continues_team_id] = (int) $team->id;
            }
        }
        $current = static function (int $teamId) use ($continued): int {
            while (isset($continued[$teamId])) {
                $teamId = $continued[$teamId];
            }
            return $teamId;
        };

        $ended = [];
        foreach ($gameRows as $game) {
            $ended[(string) $game->code] = ($game->end ?? $game->start)->getTimestamp();
        }
        $now = time();
        $last = [];
        $sides = [];
        foreach ($games as $game) {
            $teams = [];
            foreach ($game->sides as $side) {
                if ($side->teamId !== null) {
                    $teams[] = $current($side->teamId);
                }
            }
            $sides[] = $teams;
            foreach ($game->players as $player) {
                if ($player->personId !== null) {
                    $last[$player->personId] = max($last[$player->personId] ?? 0, $ended[$game->code] ?? $now);
                }
            }
        }

        $paused = [];
        foreach ($persons as $person) {
            if ($person->paused) {
                $paused[$person->id] = true;
            }
        }
        $teams = [];
        foreach ($teamRows as $team) {
            if ($team->retired_at !== null) {
                continue;
            }
            $here = array_values(
                array_filter($teamPeople[(int) $team->id] ?? [], static fn (int $id) => ! isset($paused[$id])),
            );
            $waiting = array_map(
                static fn (int $id): int => max(0, intdiv($now - ($last[$id] ?? $group->createdAt->getTimestamp()), 60)),
                $here,
            );
            $teams[] = new NextPairTeam(
                (int) $team->id,
                $waiting === [] ? 0 : min($waiting),
                $team->paused_at !== null || $here === [],
            );
        }

        $prepared = array_map(
            static fn (QueuedGame $item): array => array_values(
                array_filter(array_column($item->sides, 'teamId'), static fn (?int $id) => $id !== null),
            ),
            $queue,
        );
        $suggestion = NextPair::suggest($teams, $sides, $prepared);

        return $suggestion === null
            ? null
            : new Suggested($suggestion->teamIds, ['waitingMinutes' => $suggestion->waitingMinutes, 'met' => $suggestion->met]);
    }

    /**
     * The games on the consoles with what the session groups know of them: their group and who wears which vest.
     *
     * @return list<Current>
     */
    public function currentGames(bool $forNewGroup = false): array {
        $games = $this->current->all($forNewGroup);
        $loads = $this->repository->loads(
            array_values(array_filter(array_map(static fn (CurrentGame $game) => $game->loadId, $games))),
        );

        return array_map(
            static function (CurrentGame $game) use ($loads): array {
                $load = $game->loadId === null ? null : $loads[$game->loadId] ?? null;
                /** @var array<int,int> $vests */
                $vests = $load === null ? [] : json_decode((string) $load->vests, true, flags: JSON_THROW_ON_ERROR);
                /** @var array<int,list<int>> $teamVests */
                $teamVests = $load === null ? [] : json_decode((string) $load->teams, true, flags: JSON_THROW_ON_ERROR);
                $teams = new LoadLink(0, [], $teamVests)->teamColors(array_column($game->players, 'color', 'vest'));

                return [
                    'game'  => $game,
                    'group' => $load === null ? $game->groupId : (int) $load->group_id,
                    'vests' => $vests,
                    'teams' => $teams,
                ];
            },
            $games,
        );
    }

    /** The name the mode has everywhere else in LAC; found as the game list finds it */
    private static function modeName(Row $game): string {
        $system = (string) $game->system;
        $mode = $game->mode_id === null ? null : GameModeFactory::getById((int) $game->mode_id, ['system' => $system]);
        if ($mode === null && $game->mode_name !== null) {
            $mode = GameModeFactory::find((string) $game->mode_name, GameModeType::TEAM, $system);
        }

        return $mode?->getName() ?? '';
    }

    /**
     * The playing game of the system, else the loaded one, and the group that has it already. The new game page names
     * the system by its number, the states of the consoles are kept by its type.
     *
     * @return array{code:string|null,group:int|null,names:list<string>} With the names of its players, by which the page
     *     tells whether its form is that game
     */
    public function runningOn(string $system): array {
        if (ctype_digit($system)) {
            try {
                $system = System::get((int) $system)->type->value;
            } catch (ModelNotFoundException) {
                return ['code' => null, 'group' => null, 'names' => []];
            }
        }
        foreach ($this->currentGames(forNewGroup: true) as $current) {
            if ($current['game']->system === $system) {
                return ['code' => $current['game']->code, 'group' => $current['group'], 'names' => array_column($current['game']->players, 'name')];
            }
        }

        return ['code' => null, 'group' => null, 'names' => []];
    }

    /**
     * The groups whose results the gate hides (G-37), for the strip of the new game page.
     *
     * @return array{groups:list<array{id:int,name:string,playing:bool,until:int}>,now:int} `playing`: a game of it, or
     *     with one of its people, is loaded or running; `until`: unix time when the hiding ends by itself; `now`: the
     *     unix time `until` is compared with
     */
    public function hidden(): array {
        $hidden = $this->repository->hiddenGroups();
        if ($hidden === []) {
            return ['groups' => [], 'now' => $this->repository->now()];
        }
        $members = [];
        foreach ($this->repository->members(array_keys($hidden)) as $member) {
            $members[$member->groupId][] = $member->id;
        }
        $current = $this->currentGames();

        $groups = [];
        foreach ($hidden as $id => ['name' => $name, 'until' => $until]) {
            $groups[] = ['id' => $id, 'name' => $name, 'playing' => $this->ofGroup($current, $id, $members[$id] ?? [], []) !== [], 'until' => $until];
        }

        return ['groups' => $groups, 'now' => $this->repository->now()];
    }

    /**
     * The teams of the games on the consoles: a team is fixed with its first game (G-21), also before its result is in.
     *
     * @param string|null $reloaded System of a console whose loaded game is being replaced: it will not be played
     *
     * @return array<int,true> By team id
     */
    public function runningTeams(?string $reloaded = null): array {
        return self::teamsOf(
            array_values(
                array_filter(
                    $this->currentGames(),
                    static fn (array $current) => $current['game']->state !== 'loaded' || $current['game']->system !== $reloaded,
                ),
            ),
        );
    }

    /**
     * @param list<Current> $games
     *
     * @return array<int,true> By team id
     */
    private static function teamsOf(array $games): array {
        $teams = [];
        foreach ($games as $game) {
            foreach ($game['teams'] as $teamId) {
                $teams[$teamId] = true;
            }
        }

        return $teams;
    }

    /**
     * Who won each team game, as its mode decides it. Asked of the whole game: the ranking sees only the group's people.
     *
     * @param list<Row> $gameRows
     *
     * @return array<string,int> Colour of the winning team by game code; a drawn game has none
     */
    private function winners(array $gameRows): array {
        $codes = [];
        foreach ($gameRows as $game) {
            if ($game->game_type !== 'SOLO') {
                $codes[] = (string) $game->code;
            }
        }
        if ($codes === []) {
            return [];
        }
        $winners = [];
        foreach ($this->views->find(new GameFilter(codes: $codes)) as $game) {
            $winner = $game->mode?->getWin($game);
            if ($winner instanceof TeamView) {
                $winners[$game->code] = $winner->color;
            }
        }

        return $winners;
    }

    /**
     * The running games of a group, as payments know them: by the load, which stays the same until the result is in, where
     * the code a game is shown with (`<system>-playing`) names whatever is on the console.
     *
     * @param list<int> $memberIds
     *
     * @return array{array<int,list<string>>,array<string,string>} Load ids by person, and by the code shown
     */
    public function running(int $groupId, array $memberIds): array {
        $stored = [];
        foreach ($this->repository->games($groupId, $memberIds) as $game) {
            $stored[(string) $game->code] = ['system' => (string) $game->system, 'start' => $game->start];
        }

        return self::runningPayments($this->ofGroup($this->currentGames(), $groupId, $memberIds, $stored));
    }

    /**
     * @param list<Current> $games Of one group
     *
     * @return array{array<int,list<string>>,array<string,string>} See {@see self::running()}
     */
    private static function runningPayments(array $games): array {
        $byPerson = $byCode = [];
        foreach ($games as $current) {
            // Without a load nobody is known on its vests
            $loadId = $current['game']->loadId;
            if ($loadId === null) {
                continue;
            }
            $byCode[$current['game']->code] = $loadId;
            foreach ($current['vests'] as $personId) {
                $byPerson[$personId][] = $loadId;
            }
        }

        return [$byPerson, $byCode];
    }

    /**
     * The current games of a group, without the ones stored already.
     *
     * @param list<Current>                                             $current
     * @param list<int>                                                 $memberIds
     * @param array<string,array{system:string,start:DateTimeInterface}> $stored    The group's stored games
     *
     * @return list<Current>
     */
    private function ofGroup(array $current, int $groupId, array $memberIds, array $stored): array {
        return array_values(array_filter(
            $current,
            static function (array $entry) use ($groupId, $memberIds, $stored): bool {
                if ($entry['group'] !== $groupId && array_intersect($entry['vests'], $memberIds) === []) {
                    return false;
                }
                $game = $entry['game'];
                foreach ($stored as $played) {
                    if ($played['system'] !== $game->system) {
                        continue;
                    }
                    // The import of the finished game may leave the state of the playing one behind
                    if ($game->state === 'playing' && $played['start']->getTimestamp() === $game->start?->getTimestamp()) {
                        return false;
                    }
                    if ($game->state === 'loaded' && $played['start'] >= $game->loadedAt) {
                        return false;
                    }
                }
                return true;
            },
        ));
    }
}
