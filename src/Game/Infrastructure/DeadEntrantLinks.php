<?php

declare(strict_types=1);

namespace App\Game\Infrastructure;

use App\Competition\Models\Player as TournamentPlayer;
use App\Competition\Models\Team as TournamentTeam;
use Lsr\Db\Connection;
use Lsr\LgDomain\Db\QueryRows;
use Lsr\LgDomain\Migration\MappedGame;
use Lsr\LgDomain\Migration\MappedGameStage;

/**
 * A legacy row can name a tournament team or player that is gone, where its table has lost the key. The unified tables
 * have a key, so such a link is not moved.
 */
final class DeadEntrantLinks implements MappedGameStage
{
    /** @var array<int,true>|null */
    private ?array $teams = null;
    /** @var array<int,true>|null */
    private ?array $players = null;

    public function __construct(private readonly Connection $db) {
    }

    public function process(MappedGame $mapped): void {
        foreach ($mapped->game->teams() as $team) {
            if ($team->tournamentTeamId !== null) {
                $this->teams ??= $this->ids(TournamentTeam::TABLE, 'id_team');
                if ( ! isset($this->teams[$team->tournamentTeamId])) {
                    $team->tournamentTeamId = null;
                }
            }
        }
        foreach ($mapped->game->players() as $player) {
            if ($player->tournamentPlayerId !== null) {
                $this->players ??= $this->ids(TournamentPlayer::TABLE, 'id_player');
                if ( ! isset($this->players[$player->tournamentPlayerId])) {
                    $player->tournamentPlayerId = null;
                }
            }
        }
    }

    /**
     * @param non-empty-string $table
     *
     * @return array<int,true>
     */
    private function ids(string $table, string $column): array {
        $ids = [];
        foreach (QueryRows::fetch($this->db, 'SELECT %n FROM %n', $column, $table) as $row) {
            $ids[$row->int($column)] = true;
        }

        return $ids;
    }
}
