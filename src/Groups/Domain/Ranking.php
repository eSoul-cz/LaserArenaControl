<?php

declare(strict_types=1);

namespace App\Groups\Domain;

use Nette\Utils\Strings;

/**
 * The ranking of a group, as LaserLiga's group page makes it, only by identity instead of names.
 *
 * People: the mean skill of their games, rounded; no least number of games. Teams: 3 points for a won game and 1 for a
 * drawn one, then the sum of their scores; solo games don't count. A team that continues another one is the same team,
 * under its newest name. Equal lines keep the order of the latest game.
 *
 * @phpstan-type Line array{teamId:int|null,name:string,color:int,people:list<string>,names:list<string>,wins:int,draws:int,losses:int,score:int,games:int}
 */
final readonly class Ranking
{
    /** Team names LaserMaxx gives by itself: any other name of the same people goes first */
    private const array PLAIN_NAMES = [
        'cerveny tym', 'zeleny tym', 'modry tym', 'zluty tym', 'oceanovy tym', 'ruzovy tym',
        'cerveny', 'zeleny', 'modry', 'zluty', 'oceanovy', 'ruzovy',
        'red team', 'green team', 'blue team', 'yellow team', 'pink team', 'ocean team',
        'red', 'green', 'blue', 'yellow', 'pink', 'ocean',
    ];

    /**
     * @param list<RankedPerson> $people The best first
     * @param list<RankedTeam>   $teams  The best first
     */
    public function __construct(
        public array $people = [],
        public array $teams = [],
    ) {
    }

    /**
     * @param list<RankingGame> $games The newest first
     * @param list<RankingTeam> $teams All teams of the group, the retired ones too
     */
    public static function of(array $games, array $teams): self {
        return new self(self::people($games), self::teams($games, $teams));
    }

    /**
     * @param list<RankingGame> $games
     *
     * @return list<RankedPerson>
     */
    private static function people(array $games): array {
        $people = [];
        foreach ($games as $game) {
            foreach ($game->players as $player) {
                $people[$player->key] ??= ['id' => $player->personId, 'name' => $player->name, 'sum' => 0, 'games' => 0];
                $people[$player->key]['sum'] += $player->skill;
                $people[$player->key]['games']++;
            }
        }
        $people = array_map(
            static fn (array $person): array => $person + ['skill' => (int) round($person['sum'] / $person['games'])],
            array_values($people),
        );
        usort($people, static fn (array $a, array $b): int => $b['skill'] <=> $a['skill']);

        return array_map(
            static fn (int $at, array $person) => new RankedPerson($at + 1, $person['id'], $person['name'], $person['skill'], $person['games']),
            array_keys($people),
            $people,
        );
    }

    /**
     * @param list<RankingGame> $games
     * @param list<RankingTeam> $teams
     *
     * @return list<RankedTeam>
     */
    private static function teams(array $games, array $teams): array {
        $byId = [];
        $newer = [];
        foreach ($teams as $team) {
            $byId[$team->id] = $team;
            if ($team->continues !== null) {
                $newer[$team->continues] = $team->id;
            }
        }
        $newest = static function (int $id) use ($newer): int {
            while (isset($newer[$id])) {
                $id = $newer[$id];
            }
            return $id;
        };
        // Sides without a named team: the team of the group with exactly these people, if there is one
        $byPeople = [];
        foreach ($teams as $team) {
            $byPeople[self::peopleKey(array_map(static fn (int $id) => 'p' . $id, array_keys($team->people)))] = $newest($team->id);
        }

        /** @var array<string,Line> $lines */
        $lines = [];
        foreach ($games as $game) {
            if ($game->solo) {
                continue;
            }
            $winner = self::winner($game);
            foreach ($game->sides as $side) {
                $players = array_values(array_filter($game->players, static fn (RankingPlayer $p) => $p->color === $side->color));
                $keys = array_map(static fn (RankingPlayer $p) => $p->key, $players);
                $teamId = $side->teamId === null ? $byPeople[self::peopleKey($keys)] ?? null : $newest($side->teamId);
                if ($teamId === null && $keys === []) {
                    continue; // another group's team
                }
                $key = $teamId === null ? 'm' . self::peopleKey($keys) : 't' . $teamId;
                $lines[$key] ??= [
                    'teamId' => $teamId,
                    'name'   => '',
                    'color'  => $teamId === null ? $side->color : $byId[$teamId]->color ?? $side->color,
                    'people' => array_map(static fn (RankingPlayer $p) => $p->name, $players),
                    'names'  => [],
                    'wins'   => 0,
                    'draws'  => 0,
                    'losses' => 0,
                    'score'  => 0,
                    'games'  => 0,
                ];
                $lines[$key]['names'][] = $side->name;
                $lines[$key]['score'] += $side->score;
                $lines[$key]['games']++;
                $lines[$key][$winner === null ? 'draws' : ($winner === $side->color ? 'wins' : 'losses')]++;
            }
        }

        // A team of the group shows who is in it now, not who played its latest game
        $lines = array_map(
            static function (array $line) use ($byId): array {
                $team = $line['teamId'] === null ? null : $byId[$line['teamId']] ?? null;
                if ($team === null) {
                    $line['name'] = self::name($line['names']);
                } else {
                    $line['name'] = $team->name;
                    $line['people'] = array_values($team->people);
                }
                return $line + ['points' => 3 * $line['wins'] + $line['draws']];
            },
            array_values($lines),
        );
        usort($lines, static fn (array $a, array $b): int => [$b['points'], $b['score']] <=> [$a['points'], $a['score']]);

        return array_map(
            static fn (int $at, array $line) => new RankedTeam(
                $at + 1,
                $line['teamId'],
                $line['name'],
                $line['color'],
                $line['people'],
                $line['points'],
                $line['wins'],
                $line['draws'],
                $line['losses'],
                $line['score'],
                $line['games'],
            ),
            array_keys($lines),
            $lines,
        );
    }

    /** @param list<string> $keys */
    private static function peopleKey(array $keys): string {
        sort($keys);
        return implode('-', $keys);
    }

    /**
     * The colour of the winning team, null for a draw: as the game modes of LaserMaxx decide it.
     */
    private static function winner(RankingGame $game): ?int {
        if ($game->lives !== null) {
            return self::lastAlive($game, $game->lives);
        }
        $sides = $game->sides;
        usort($sides, static fn (RankingSide $a, RankingSide $b): int => $b->score <=> $a->score);
        if (count($sides) === 2 && $sides[0]->score + $sides[0]->bonus === $sides[1]->score + $sides[1]->bonus) {
            return null;
        }

        return $sides[0]->color ?? null;
    }

    /** Counter Strike: a team is out when its lives less its deaths are 0 */
    private static function lastAlive(RankingGame $game, int $lives): ?int {
        $teams = [];
        foreach ($game->sides as $side) {
            $teams[$side->color] = ['alive' => 0, 'hits' => 0];
        }
        foreach ($game->players as $player) {
            if (isset($teams[$player->color])) {
                $teams[$player->color]['alive'] += $lives - $player->deaths;
                $teams[$player->color]['hits'] += $player->hits;
            }
        }
        if (count($teams) === 2) {
            [$first, $second] = array_keys($teams);
            if ($teams[$first]['alive'] === 0 && $teams[$second]['alive'] > 0) {
                return $second;
            }
            if ($teams[$first]['alive'] > 0 && $teams[$second]['alive'] === 0) {
                return $first;
            }
            return match ($teams[$first]['hits'] <=> $teams[$second]['hits']) {
                1       => $first,
                -1      => $second,
                default => null,
            };
        }
        $winner = null;
        $most = 0;
        foreach ($teams as $color => $team) {
            if ($team['alive'] !== 0 && $team['hits'] > $most) {
                $most = $team['hits'];
                $winner = $color;
            }
        }

        return $winner;
    }

    /**
     * LaserLiga's choice among the names the same people played under: the first that is not one LaserMaxx gives by
     * itself, else the oldest.
     *
     * @param list<string> $names The newest first
     */
    private static function name(array $names): string {
        return array_find(
            $names,
            static fn (string $name) => ! in_array(strtolower(Strings::toAscii($name)), self::PLAIN_NAMES, true),
        ) ?? (string) array_last($names);
    }
}
