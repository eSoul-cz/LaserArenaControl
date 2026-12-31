<?php

declare(strict_types=1);

namespace App\Groups\Application;

use App\Groups\Domain\NameKey;
use App\Groups\Domain\Ranking;
use App\Groups\Domain\RankingGame;
use App\Groups\Domain\RankingPlayer;
use App\Groups\Domain\RankingSide;
use App\Groups\Domain\RankingTeam;
use App\Groups\Infrastructure\MemberRow;
use Dibi\Row;

/**
 * The stored games of a group as {@see Ranking} reads them. Only the group's people are ranked; a player of the group's
 * own game who is nobody's person (a game added to the group later) is ranked by the typed name, as LaserLiga does.
 */
final class GroupRanking
{
    /**
     * @param array<int,MemberRow>              $members
     * @param list<Row>                         $teamRows
     * @param array<int,list<int>>              $teamPeople
     * @param list<Row>                         $gameRows   The oldest first
     * @param array<int,list<Row>>              $players    By game
     * @param array<int,list<Row>>              $sides      By game
     * @param array<string,array<int,int>>      $teamGames  Team by game code and colour
     * @param array<string,int>                 $winners    Colour of the winning team by game code; none for a draw
     */
    public static function of(
        int   $groupId,
        array $members,
        array $teamRows,
        array $teamPeople,
        array $gameRows,
        array $players,
        array $sides,
        array $teamGames,
        array $winners,
    ): Ranking {
        $byName = [];
        foreach ($members as $id => $member) {
            $byName[NameKey::of($member->displayName())] ??= $id;
        }

        $games = [];
        foreach (array_reverse($gameRows) as $game) {
            $id = (int) $game->id;
            $rows = $players[$id] ?? [];
            $present = array_filter(array_map(static fn (Row $player) => $player->roster_member_id, $rows));
            $own = $game->group_id !== null && (int) $game->group_id === $groupId;
            $ranked = [];
            foreach ($rows as $player) {
                $personId = $player->roster_member_id === null ? null : (int) $player->roster_member_id;
                if ($personId === null) {
                    if ( ! $own) {
                        continue;
                    }
                    $name = (string) $player->name;
                    $key = NameKey::of($name);
                    $personId = $byName[$key] ?? null;
                    if ($personId !== null && (in_array($personId, $present, false) || isset($ranked['p' . $personId]))) {
                        $personId = null; // two of one name in one game are two people
                    }
                    $identity = $personId === null ? 'n' . ($key === '' ? $name : $key) : 'p' . $personId;
                    // LaserLiga knows them by name only, the game by their vests: each keeps a line
                    for ($namesake = 2, $base = $identity; $personId === null && isset($ranked[$identity]); $namesake++) {
                        $identity = $base . '#' . $namesake;
                    }
                } elseif (isset($members[$personId])) {
                    $identity = 'p' . $personId;
                } else {
                    continue; // another group's person
                }
                $ranked[$identity] ??= new RankingPlayer(
                    $identity,
                    $personId,
                    $personId === null ? (string) $player->name : $members[$personId]->displayName(),
                    (int) $player->skill,
                    (int) ($player->color ?? 0),
                    (int) $player->vest,
                );
            }
            $games[] = new RankingGame(
                $game->game_type === 'SOLO',
                array_values($ranked),
                array_map(
                    static fn (Row $side) => new RankingSide(
                        (int) ($side->color ?? 0),
                        (string) ($side->name ?? ''),
                        $teamGames[(string) $game->code][(int) ($side->color ?? 0)] ?? null,
                        (int) $side->score,
                    ),
                    $sides[$id] ?? [],
                ),
                $winners[(string) $game->code] ?? null,
                (string) $game->code,
            );
        }

        $teams = [];
        foreach ($teamRows as $team) {
            $people = [];
            foreach ($teamPeople[(int) $team->id] ?? [] as $personId) {
                if (isset($members[$personId])) {
                    $people[$personId] = $members[$personId]->displayName();
                }
            }
            $teams[] = new RankingTeam(
                (int) $team->id,
                (string) $team->name,
                (int) $team->color,
                $people,
                $team->continues_team_id === null ? null : (int) $team->continues_team_id,
            );
        }

        return Ranking::of($games, $teams);
    }
}
