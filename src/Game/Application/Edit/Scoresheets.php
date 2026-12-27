<?php

declare(strict_types=1);

namespace App\Game\Application\Edit;

use App\Game\Domain\Scoring\Scoresheet;
use App\Game\Domain\Scoring\SheetPlayer;
use App\Game\Domain\Scoring\SheetTeam;
use Lsr\LgDomain\Game\Game;
use Lsr\LgDomain\Game\Player;
use Lsr\LgDomain\Game\Stats\LaserMaxxPlayerStats;
use Lsr\LgDomain\Game\Team;

/**
 * The {@see Scoresheet} of a game, and the game given what a sheet says.
 */
final class Scoresheets
{
    /** A team keeps its colour when the game is written again; one without a colour is known by its row */
    public static function key(Team $team): string {
        return $team->color === null ? 'i' . $team->id : 'c' . $team->color;
    }

    public static function of(Game $game): Scoresheet {
        $places = HandResults::places($game);
        $teams = [];
        foreach ($game->teams() as $team) {
            $key = self::key($team);
            $teams[$key] = new SheetTeam($team->score, $team->bonus, $team->position, $places[$key] ?? null);
        }
        $players = [];
        foreach ($game->players() as $player) {
            $players[$player->vest] = self::player($player);
        }

        return new Scoresheet($teams, $players);
    }

    public static function write(Scoresheet $sheet, Game $game): void {
        $places = [];
        foreach ($game->teams() as $team) {
            $key = self::key($team);
            $of = $sheet->teams[$key] ?? null;
            if ($of === null) {
                continue;
            }
            $team->score = $of->score;
            $team->bonus = $of->bonus;
            $team->position = $of->position;
            if ($of->handPosition !== null) {
                $places[$key] = $of->handPosition;
            }
        }
        HandResults::setPlaces($game, $places);
        foreach ($game->players() as $player) {
            $of = $sheet->players[$player->vest] ?? null;
            if ($of === null) {
                continue;
            }
            $player->score = $of->score;
            $player->position = $of->position;
            if ($player->stats instanceof LaserMaxxPlayerStats) {
                $player->stats->scoreBonus = $of->survivalBonus;
            }
        }
    }

    private static function player(Player $player): SheetPlayer {
        $stats = $player->stats;

        return new SheetPlayer(
            $player->score,
            $stats instanceof LaserMaxxPlayerStats ? $stats->scoreBonus : 0,
            $player->team === null ? null : self::key($player->team),
            $player->position,
        );
    }
}
