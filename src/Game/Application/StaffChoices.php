<?php

declare(strict_types=1);

namespace App\Game\Application;

use App\Game\Application\Edit\EditRefused;
use App\Game\Application\Edit\GameScores;
use App\Game\Application\Edit\HandModes;
use App\Game\Application\Query\StoredGame;
use App\GameModels\Factory\GameModeFactory;
use App\GameModels\Game\GameModes\AbstractMode;
use App\GameModels\Game\Lasermaxx\Game as LaserMaxxGame;
use App\GameModels\Game\Lasermaxx\Player as LaserMaxxPlayer;
use App\GameModels\Game\Lasermaxx\Team as LaserMaxxTeam;
use App\Models\GameGroup;
use Lsr\Lg\Results\Enums\GameModeType;
use Lsr\LgDomain\Game\Game;
use Lsr\LgDomain\Game\Stats\LaserMaxxPlayerStats;
use Lsr\Orm\Exceptions\ModelNotFoundException;
use Lsr\Orm\Model;
use Psr\Log\LoggerInterface;

/**
 * What the staff may have changed of a stored game stays when its result file is written again: the mode (its legacy
 * number, title, type and catalogue code, with the teams a change to a solo mode left) and the group, also a group the
 * game was taken out of. The file sets them only for a game that is not stored yet; it renews the results and the hits,
 * with the scores of the mode that is set, counted as a change of mode by hand counts them. This is the one place of
 * that rule.
 */
final readonly class StaffChoices
{
    public function __construct(
        private ParsedGameMapper $mapper,
        private GameScores       $scores,
        private HandModes        $modes,
        private LoggerInterface  $logger,
    ) {
    }

    /**
     * Before the game is mapped to the domain: the mode, title, type, teams and group of the stored game replace the
     * ones of the file.
     *
     * @param LaserMaxxGame<*, *> $parsed A game with its code
     */
    public function keep(LaserMaxxGame $parsed, StoredGame $stored): void {
        $game = $stored->game;
        $fileMode = $parsed->mode instanceof AbstractMode ? $parsed->mode : null;
        $mode = $stored->modeNumber === null
            ? $fileMode
            : GameModeFactory::getById($stored->modeNumber, ['system' => $parsed::SYSTEM]) ?? $fileMode;
        if ($mode !== null && ($mode->id !== $fileMode?->id || $parsed->gameType->value !== $game->type->value)) {
            $this->rescore($parsed, $fileMode, $mode, $game);
        }
        $parsed->mode = $mode;
        if ($game->modeName !== null) {
            $parsed->modeName = $game->modeName;
        }
        try {
            $parsed->group = $game->groupId === null ? null : GameGroup::get($game->groupId);
        } catch (ModelNotFoundException) {
            $parsed->group = null;
        }
    }

    /**
     * The mapped game keeps the catalogue mode it has: it may not be what the mapping gives its title today.
     */
    public static function keepCatalogueMode(Game $game, StoredGame $stored): void {
        $game->modeCode = $stored->game->modeCode;
    }

    /**
     * Give the game of the file the type, teams and scores of the stored mode. The domain game counts them; the parsed
     * one takes them over, so that what a save of it writes (the tournament match) has them too.
     *
     * @param LaserMaxxGame<*, *> $parsed
     */
    private function rescore(LaserMaxxGame $parsed, ?AbstractMode $fileMode, AbstractMode $mode, Game $stored): void {
        $file = $this->mapper->map($parsed);
        $colors = [];
        foreach ($file->players() as $player) {
            $colors[$player->vest] = $stored->player($player->vest)?->team->color ?? $player->team?->color;
        }
        try {
            $game = $this->scores->change(
                $file,
                $fileMode === null ? null : $this->modes->of($fileMode, $file->system),
                $this->modes->of($mode, $file->system)->withType($stored->type),
                $colors,
            );
        } catch (EditRefused $e) {
            // A file that lacks what the stored mode needs is still imported, with its own scores
            $this->logger->warning('The scores of the mode set by hand were not counted.', ['exception' => $e]);
            $game = $file;
        }

        $parsed->gameType = GameModeType::from($stored->type->value);
        foreach ($parsed->players->getAll() as $player) {
            assert($player instanceof LaserMaxxPlayer);
            $changed = $game->player((int) $player->vest);
            $color = $parsed->gameType->value === $game->type->value ? $changed?->team?->color : $colors[(int) $player->vest] ?? null;
            $team = $color === null ? null : $parsed->teams->get($color);
            if ($team instanceof LaserMaxxTeam) {
                $player->team = $team;
            }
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
        $parsed->mode = $mode;
        $parsed->reorder();
    }

    private static function position(Model $model): int {
        assert($model instanceof LaserMaxxPlayer || $model instanceof LaserMaxxTeam);

        return $model->position;
    }
}
