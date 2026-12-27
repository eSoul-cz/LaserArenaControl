<?php

declare(strict_types=1);

namespace App\Competition\Services;

use App\Competition\Models\Game;
use App\Competition\Models\GameTeam;
use App\Competition\Models\Group;
use App\Competition\Models\Player;
use App\Competition\Models\Team;
use App\Competition\Models\Tournament;
use Dibi\Row;
use Lsr\Db\DB;

/**
 * What `/api/tournament` answers: plain values, in which things point to each other by id. The models are not sent as
 * they are: each leads back to its tournament and to its neighbours, so their graph has no end.
 */
final class TournamentApiData
{
    /**
     * The tournament's own values.
     *
     * @return array<string,mixed>
     */
    public function values(Tournament $tournament): array {
        $group = $tournament->group;
        $league = $tournament->league;

        return [
            'id'          => $tournament->id,
            'idPublic'    => $tournament->idPublic,
            'name'        => $tournament->name,
            'description' => $tournament->description,
            'image'       => $tournament->image,
            'format'      => $tournament->format,
            'teamsInGame' => $tournament->teamsInGame,
            'teamSize'    => $tournament->teamSize,
            'subCount'    => $tournament->subCount,
            'points'      => $tournament->points,
            'gameLength'  => $tournament->gameLength,
            'gamePause'   => $tournament->gamePause,
            'active'      => $tournament->active,
            'start'       => $tournament->start,
            'end'         => $tournament->end,
            'group'       => $group === null ? null : ['id' => $group->id, 'name' => $group->name],
            'league'      => $league === null ? null : [
                'id'          => $league->id,
                'idPublic'    => $league->idPublic,
                'name'        => $league->name,
                'description' => $league->description,
                'image'       => $league->image,
            ],
        ];
    }

    /**
     * The groups, teams, players and matches of the tournament, in a fixed number of queries. Players have no contact
     * details: the address answers everyone on the arena's network.
     *
     * @return array{groups:list<array<string,mixed>>,teams:list<array<string,mixed>>,players:list<array<string,mixed>>,games:list<array<string,mixed>>}
     */
    public function details(Tournament $tournament): array {
        $id = $tournament->id;

        $slots = [];
        $rows = DB::select([GameTeam::TABLE, 't'], '[t.id_game], [t.key], [t.id_team], [t.position], [t.score], [t.points]')
            ->join(Game::TABLE, 'g')
            ->on('[g.id_game] = [t.id_game]')
            ->where('[g.id_tournament] = %i', $id)
            ->orderBy('[t.id_game], [t.key]')
            ->fetchAll(cache: false);
        foreach ($rows as $row) {
            $slots[$row->id_game][] = [
                'key'      => $row->key,
                'team'     => $row->id_team,
                'position' => $row->position,
                'score'    => $row->score,
                'points'   => $row->points,
            ];
        }

        return [
            'groups'  => $this->rows(
                Group::TABLE,
                '[id_group], [id_public], [name]',
                $id,
                '[id_group]',
                static fn (Row $row): array => ['id' => $row->id_group, 'idPublic' => $row->id_public, 'name' => $row->name],
            ),
            'teams'   => $this->rows(
                Team::TABLE,
                '[id_team], [id_public], [name], [image], [points]',
                $id,
                '[id_team]',
                static fn (Row $row): array => [
                    'id'       => $row->id_team,
                    'idPublic' => $row->id_public,
                    'name'     => $row->name,
                    'image'    => $row->image,
                    'points'   => $row->points,
                ],
            ),
            'players' => $this->rows(
                Player::TABLE,
                '[id_player], [id_public], [id_team], [nickname], [name], [surname], [captain], [sub], [skill], [image]',
                $id,
                '[id_player]',
                static fn (Row $row): array => [
                    'id'       => $row->id_player,
                    'idPublic' => $row->id_public,
                    'team'     => $row->id_team,
                    'nickname' => $row->nickname,
                    'name'     => $row->name,
                    'surname'  => $row->surname,
                    'captain'  => (bool) $row->captain,
                    'sub'      => (bool) $row->sub,
                    'skill'    => $row->skill,
                    'image'    => $row->image,
                ],
            ),
            'games'   => $this->rows(
                Game::TABLE,
                '[id_game], [id_public], [id_group], [code], [start]',
                $id,
                '[start], [id_game]',
                static fn (Row $row): array => [
                    'id'       => $row->id_game,
                    'idPublic' => $row->id_public,
                    'group'    => $row->id_group,
                    'code'     => $row->code,
                    'start'    => $row->start,
                    'teams'    => $slots[$row->id_game] ?? [],
                ],
            ),
        ];
    }

    /**
     * @param non-empty-string $table
     * @param callable(Row):array<string,mixed> $values
     *
     * @return list<array<string,mixed>>
     */
    private function rows(string $table, string $columns, ?int $tournament, string $order, callable $values): array {
        $rows = DB::select($table, $columns)
            ->where('[id_tournament] = %i', $tournament)
            ->orderBy($order)
            ->fetchAll(cache: false);

        return array_values(array_map($values, $rows));
    }
}
