<?php

declare(strict_types=1);

namespace App\Game\Application;

use App\Game\Application\Edit\EditRefused;
use App\Game\Application\Edit\GameScores;
use App\Game\Application\Edit\HandMode;
use App\Game\Application\Edit\HandModes;
use App\GameModels\Game\GameModes\AbstractMode;
use App\GameModels\Game\Lasermaxx\Game as LaserMaxxGame;
use App\GameModels\Game\Lasermaxx\GameModes\ScoreBonusMode;
use App\GameModels\Game\Lasermaxx\Player as LaserMaxxPlayer;
use App\GameModels\Game\Lasermaxx\Team as LaserMaxxTeam;
use Lsr\Lg\Results\Enums\GameModeType;
use Lsr\LgDomain\Game\Game;
use Lsr\LgDomain\Game\Stats\LaserMaxxPlayerStats;
use Lsr\LgDomain\Game\System;
use Lsr\Orm\Model;
use Psr\Log\LoggerInterface;

/**
 * The scores of a parsed game, counted as a change by hand counts them: the domain game counts, the parsed one takes
 * them over, so that everything a save of it writes (the tournament match) has them too.
 */
final readonly class ParsedScores
{
    public function __construct(
        private ParsedGameMapper $mapper,
        private GameScores       $scores,
        private HandModes        $modes,
        private LoggerInterface  $logger,
    ) {
    }

    /**
     * The console's import gives the survival bonus of the modes that have a class. A mode an arena made itself of the
     * survival base mode gets it here, by the rule a change of mode by hand has.
     *
     * @param LaserMaxxGame<*, *> $parsed A game with its code
     */
    public function arenaBonus(LaserMaxxGame $parsed): void {
        $mode = $parsed->mode instanceof AbstractMode ? $parsed->mode : null;
        if ($mode === null || $mode instanceof ScoreBonusMode) {
            return;
        }
        $hand = $this->modes->of($mode, System::from($parsed::SYSTEM));
        if ($hand->bonusNeedsAmmo === null) {
            return;
        }
        $game = $this->mapper->map($parsed);
        try {
            $this->scores->award($game, $hand->bonusNeedsAmmo);
        } catch (EditRefused $e) {
            $this->logger->warning('The survival bonus of the mode was not counted.', ['exception' => $e]);
            return;
        }
        $this->takeOver($parsed, $game);
    }

    /**
     * Give the parsed game the type, teams and scores of another mode than the file's.
     *
     * @param LaserMaxxGame<*, *> $parsed A game with its code
     * @param array<int,int|null> $colors The team colour of each player by vest, where the kind of game changes
     */
    public function change(LaserMaxxGame $parsed, ?AbstractMode $fileMode, HandMode $to, array $colors): void {
        $game = $this->mapper->map($parsed);
        try {
            $game = $this->scores->change($game, $fileMode === null ? null : $this->modes->of($fileMode, $game->system), $to, $colors);
        } catch (EditRefused $e) {
            // A file that lacks what the stored mode needs is still imported, with its own scores
            $this->logger->warning('The scores of the mode set by hand were not counted.', ['exception' => $e]);
            $parsed->gameType = GameModeType::from($to->type->value);
            $this->move($parsed, $colors);
            return;
        }
        $this->takeOver($parsed, $game);
    }

    /**
     * @param LaserMaxxGame<*, *> $parsed
     * @param array<int,int|null> $colors
     */
    private function move(LaserMaxxGame $parsed, array $colors): void {
        foreach ($parsed->players->getAll() as $player) {
            assert($player instanceof LaserMaxxPlayer);
            $color = $colors[(int) $player->vest] ?? null;
            $team = $color === null ? null : $parsed->teams->get($color);
            if ($team instanceof LaserMaxxTeam) {
                $player->team = $team;
            }
        }
    }

    /** @param LaserMaxxGame<*, *> $parsed */
    private function takeOver(LaserMaxxGame $parsed, Game $game): void {
        $parsed->gameType = GameModeType::from($game->type->value);
        $colors = [];
        foreach ($game->players() as $player) {
            $colors[$player->vest] = $player->team?->color;
        }
        $this->move($parsed, $colors);
        foreach ($parsed->players->getAll() as $player) {
            assert($player instanceof LaserMaxxPlayer);
            $changed = $game->player((int) $player->vest);
            if ($changed === null) {
                continue;
            }
            $player->score = $changed->score;
            $player->position = $changed->position;
            if ($changed->stats instanceof LaserMaxxPlayerStats) {
                $player->scoreBonus = $changed->stats->scoreBonus;
            }
        }
        foreach ($parsed->teams->getAll() as $team) {
            assert($team instanceof LaserMaxxTeam);
            $changed = $game->team((int) $team->color);
            if ($changed !== null) {
                $team->score = $changed->score;
                $team->position = $changed->position;
            }
        }
        if (isset($game->meta['legacy'])) {
            $parsed->setMetaValue('legacy', $game->meta['legacy']);
        }

        // The sorted lists the reorder ranks by: a list the parser's rules made keeps the order of the file's scores.
        // sort() reorders the collection it is called on: on copies, the lists keep their keys.
        $byPosition = static fn (Model $a, Model $b): int => self::position($a) <=> self::position($b);
        $players = clone $parsed->players;
        $players->sort($byPosition);
        $parsed->playersSorted = $players;
        $teams = clone $parsed->teams;
        $teams->sort($byPosition);
        $parsed->teamsSorted = $teams;
        // The tournament match of the game takes its results from here
        $parsed->reorder();
    }

    private static function position(Model $model): int {
        assert($model instanceof LaserMaxxPlayer || $model instanceof LaserMaxxTeam);

        return $model->position;
    }
}
