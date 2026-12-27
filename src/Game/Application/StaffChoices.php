<?php

declare(strict_types=1);

namespace App\Game\Application;

use App\Competition\Models\Game as TournamentGame;
use App\Competition\Models\Player as TournamentPlayer;
use App\Competition\Models\Team as TournamentTeam;
use App\Game\Application\Edit\HandModes;
use App\Game\Application\Edit\OriginalState;
use App\Game\Application\Query\StoredGame;
use App\GameModels\Factory\GameModeFactory;
use App\GameModels\Game\GameModes\AbstractMode;
use App\GameModels\Game\Lasermaxx\Game as LaserMaxxGame;
use App\GameModels\Game\Lasermaxx\Player as LaserMaxxPlayer;
use App\GameModels\Game\Lasermaxx\Team as LaserMaxxTeam;
use App\Models\GameGroup;
use Lsr\LgDomain\Game\Game;
use Lsr\LgDomain\Game\Player;
use Lsr\LgDomain\Game\System;
use Lsr\Orm\Exceptions\ModelNotFoundException;

/**
 * What the staff may have changed of a stored game stays when its result file is written again: the mode (its legacy
 * number, title, type and catalogue code, with the teams a change to a solo mode left), the group, also a group the
 * game was taken out of, and the tournament match with its teams, players and bonus points, also one taken back. The
 * file sets them only for a game that is not stored yet; it renews the results and the hits, with the scores of the
 * mode that is set, counted as a change of mode by hand counts them. This is the one place of that rule.
 */
final readonly class StaffChoices
{
    public function __construct(
        private ParsedScores $scores,
        private HandModes    $modes,
    ) {
    }

    /**
     * Before the game is mapped to the domain: what the staff set of the stored game replaces what the file says.
     *
     * @param LaserMaxxGame<*, *> $parsed A game with its code
     */
    public function keep(LaserMaxxGame $parsed, StoredGame $stored): void {
        $game = $stored->game;
        // Before the scores: bonus points count for the places
        $this->keepMatch($parsed, $game);
        $fileMode = $parsed->mode instanceof AbstractMode ? $parsed->mode : null;
        $mode = $stored->modeNumber === null
            ? $fileMode
            : GameModeFactory::getById($stored->modeNumber, ['system' => $parsed::SYSTEM]) ?? $fileMode;
        if ($mode !== null && ($mode->id !== $fileMode?->id || $parsed->gameType->value !== $game->type->value)) {
            $colors = [];
            foreach ($parsed->players->getAll() as $player) {
                assert($player instanceof LaserMaxxPlayer);
                $vest = (int) $player->vest;
                $colors[$vest] = $game->player($vest)?->team->color ?? $player->team?->color;
            }
            $this->scores->change($parsed, $fileMode, $this->modes->of($mode, System::from($parsed::SYSTEM))->withType($game->type), $colors);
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
     * The mapped game keeps the catalogue mode it has: it may not be what the mapping gives its title today. Of the
     * players the file lost it keeps what they had before a change of mode, too.
     */
    public static function keepOnGame(Game $game, StoredGame $stored): void {
        $game->modeCode = $stored->game->modeCode;
        $vests = array_map(static fn (Player $player): int => $player->vest, $game->players());
        OriginalState::keepLost($stored->game, $game, $vests);
    }

    /** @param LaserMaxxGame<*, *> $parsed */
    private function keepMatch(LaserMaxxGame $parsed, Game $stored): void {
        $byPoints = false;
        $teams = [];
        foreach ($parsed->teams->getAll() as $team) {
            assert($team instanceof LaserMaxxTeam);
            $teams[] = $team;
            $kept = $stored->team((int) $team->color);
            if ($kept === null) {
                continue;
            }
            $team->bonus = $kept->bonus;
            $byPoints = $byPoints || $kept->bonus !== null;
            $team->tournamentTeam = $kept->tournamentTeamId === null ? null : TournamentTeam::get($kept->tournamentTeamId);
        }
        foreach ($parsed->players->getAll() as $player) {
            assert($player instanceof LaserMaxxPlayer);
            $kept = $stored->player((int) $player->vest);
            if ($kept !== null) {
                $player->tournamentPlayer = $kept->tournamentPlayerId === null ? null : TournamentPlayer::get($kept->tournamentPlayerId);
            }
        }
        $parsed->tournamentGame = TournamentGame::query()->where('[code] = %s', $parsed->code)->first(false);
        if ($byPoints) {
            usort($teams, static fn (LaserMaxxTeam $a, LaserMaxxTeam $b): int => $b->getScore() <=> $a->getScore());
            foreach ($teams as $index => $team) {
                $team->position = $index + 1;
            }
        }
    }
}
