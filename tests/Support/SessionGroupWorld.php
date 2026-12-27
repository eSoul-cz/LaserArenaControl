<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Groups\Application\GroupChanges;
use App\Groups\Application\Groups;
use App\Groups\Application\People;
use App\Groups\Application\Teams;
use App\Groups\Infrastructure\GroupRepository;
use DateTimeImmutable;
use Lsr\Core\App;
use Lsr\Db\DB;
use Lsr\LgDomain\Db\DibiGameRepository;
use Lsr\LgDomain\Game\Game;
use Lsr\LgDomain\Game\Player;
use Lsr\LgDomain\Game\System;
use Lsr\LgDomain\Game\Team;
use RuntimeException;

/**
 * Session groups with people, teams and finished games in the unified tables: for the tests of the groups and for
 * trying the drawer (`php tests/bin/session-groups-demo.php`).
 */
final class SessionGroupWorld
{
    private const array SCHOOL = [
        'Anička', 'Bára', 'Cyril', 'David', 'Ela', 'Filip', 'Gábina', 'Honza', 'Iva', 'Jakub', 'Kuba K', 'Lucka', 'Matěj',
        'Nela', 'Ondra', 'Petr', 'Radek', 'Sára', 'Tomáš', 'Vašek', 'Zuzka', 'Adam', 'Bětka', 'Dan', 'Eliška', 'Fanda',
        'Háta', 'Kryštof', 'Majda', 'Štěpán',
    ];

    private const array BIRTHDAY = ['Kuba', 'Terka', 'Míša', 'Šimon', 'Klára', 'Vojta', 'Natka', 'Robin'];

    /**
     * 30 children in six teams and two teachers who play for free, nine games of two teams each.
     *
     * @return int The group
     */
    public static function school(string $name = 'ZŠ Komenského 6.B', int $games = 9): int {
        $group = self::groups()->create($name);
        self::arrived($group->id, $games * 20 + 10);
        $ids = self::add($group->id, self::SCHOOL);
        foreach (self::add($group->id, ['Paní učitelka', 'Pan učitel']) as $teacher) {
            self::change($group->id, fn () => self::people()->update($group->id, $teacher, ['free' => true]));
        }
        $teams = [];
        foreach (['Draci', 'Sokoli', 'Rysi', 'Vlci', 'Lišky', 'Medvědi'] as $color => $team) {
            $people = array_slice($ids, $color * 5, 5);
            $teams[] = [
                'id'     => self::change($group->id, static fn () => self::teamsService()->add($group->id, $team, $color, $people)),
                'name'   => $team,
                'color'  => $color,
                'people' => array_slice(self::SCHOOL, $color * 5, 5),
                'ids'    => $people,
            ];
        }
        for ($number = 0; $number < $games; $number++) {
            $first = $teams[$number % 6];
            $second = $teams[($number + 1 + intdiv($number, 6)) % 6];
            self::game($group->id, [$first, $second], new DateTimeImmutable('-' . (($games - $number) * 20) . ' minutes'));
        }

        return $group->id;
    }

    /**
     * A birthday of eight children in two teams with two games behind them.
     *
     * @return int The group
     */
    public static function birthday(string $name = 'Kubovy narozeniny', int $games = 2): int {
        $group = self::groups()->create($name);
        self::arrived($group->id, $games * 25 + 10);
        $ids = self::add($group->id, self::BIRTHDAY);
        $teams = [];
        foreach ([[0, 'Červení'], [1, 'Zelení']] as [$color, $team]) {
            $people = array_slice($ids, $color * 4, 4);
            $teams[] = [
                'id'     => self::change($group->id, static fn () => self::teamsService()->add($group->id, $team, $color, $people)),
                'name'   => $team,
                'color'  => $color,
                'people' => array_slice(self::BIRTHDAY, $color * 4, 4),
                'ids'    => $people,
            ];
        }
        for ($number = 0; $number < $games; $number++) {
            self::game($group->id, $teams, new DateTimeImmutable('-' . (($games - $number) * 25) . ' minutes'));
        }

        return $group->id;
    }

    /**
     * Store a finished game of the group between teams, linked to its people.
     *
     * @param list<array{id:int|null,name:string,color:int,people:list<string>,ids:list<int|null>}> $teams
     *
     * @return string The code of the game
     */
    public static function game(?int $groupId, array $teams, DateTimeImmutable $start, ?string $code = null): string {
        $code ??= 'g' . bin2hex(random_bytes(6));
        $game = new Game(System::Evo5, $code, $start, modeName: 'Team deathmatch', end: $start->modify('+15 minutes'), groupId: $groupId);
        $vest = 0;
        foreach ($teams as $position => $team) {
            $side = new Team($team['color'], $team['name'], 1000 - $position * 100, position: $position + 1);
            $game->addTeam($side);
            foreach ($team['people'] as $i => $name) {
                $player = new Player(System::Evo5, ++$vest, $name, 1000 - $vest * 10, 500 - $vest * 7, position: $vest);
                $player->rosterMemberId = $team['ids'][$i] ?? null;
                $game->addPlayer($player, $side);
            }
        }
        self::service(DibiGameRepository::class)->save($game);
        foreach ($teams as $team) {
            if ($team['id'] !== null) {
                self::service(GroupRepository::class)->playedAs($code, $team['color'], $team['id']);
            }
        }

        return $code;
    }

    /**
     * @param list<string> $names
     *
     * @return list<int>
     */
    public static function add(int $groupId, array $names): array {
        return self::change(
            $groupId,
            static fn () => self::people()->add(
                $groupId,
                array_map(
                    static fn (string $name) => [
                        'name'          => $name,
                        'code'          => null,
                        'label'         => null,
                        'stars'         => null,
                        'preferredVest' => null,
                        'teamId'        => null,
                        'addedBy'       => 'staff',
                    ],
                    $names,
                ),
            ),
        );
    }

    /**
     * @template T
     *
     * @param callable(): T $write
     *
     * @return T
     */
    public static function change(int $groupId, callable $write): mixed {
        $result = [];
        self::service(GroupChanges::class)->change($groupId, static function () use ($write, &$result): void {
            $result[] = $write();
        });

        return $result[0];
    }

    /** The group was made before its first game */
    private static function arrived(int $groupId, int $minutesAgo): void {
        DB::getConnection()->query(
            'UPDATE [game_groups] SET [created_at] = %dt WHERE [id_group] = %i',
            new DateTimeImmutable('-' . $minutesAgo . ' minutes'),
            $groupId,
        );
    }

    private static function groups(): Groups {
        return self::service(Groups::class);
    }

    private static function people(): People {
        return self::service(People::class);
    }

    private static function teamsService(): Teams {
        return self::service(Teams::class);
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $type
     *
     * @return T
     */
    private static function service(string $type): object {
        return App::getServiceByType($type) ?? throw new RuntimeException('No service ' . $type);
    }
}
