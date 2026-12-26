<?php

declare(strict_types=1);

namespace App\Competition\Services;

use App\Competition\Models\Game as TournamentGame;
use App\Game\Application\View\GameViews;
use App\Game\Application\View\TeamView;

/**
 * The results of a tournament match after its stored game changed: score, place and points of its teams, and the
 * standings of the tournament. What the game data extension does when a legacy game is saved.
 */
final readonly class StoredMatchResults
{
    public function __construct(
        private GameViews          $games,
        private TournamentProvider $tournaments,
    ) {
    }

    /**
     * A game that is no match is left alone.
     */
    public function update(string $code): void {
        $match = TournamentGame::query()->where('[code] = %s', $code)->first(false);
        $game = $match === null ? null : $this->games->byCode($code);
        $mode = $game?->mode;
        if ($match === null || $game === null || $mode === null) {
            return;
        }
        $win = $mode->getWin($game);
        $points = $match->tournament->points;
        foreach ($game->teams as $team) {
            foreach ($match->teams as $slot) {
                if ($slot->team === null || $team->tournamentTeamId !== $slot->team->id) {
                    continue;
                }
                $slot->score = $team->getScore();
                $slot->position = $team->position;
                $slot->points = match (true) {
                    $win === null => $points->draw,
                    $win instanceof TeamView && $win->color === $team->color => $points->win,
                    default => $points->loss,
                };
                $slot->save();
            }
        }
        $this->standings($match);
    }

    public function standings(TournamentGame $match): void {
        $this->tournaments->recalcTeamPoints($match->tournament);
        $this->tournaments->cleanTournamentCache($match->tournament);
    }
}
