<?php

declare(strict_types=1);

namespace App\Competition\Services;

use App\Competition\Models\Game as TournamentGame;
use App\Competition\Models\GameTeam;
use App\Competition\Models\Team as TournamentTeam;
use App\Competition\Models\Tournament;
use App\Game\Application\View\GameViews;
use App\Game\Application\View\TeamView;
use Lsr\Caching\Cache;
use Lsr\Orm\Exceptions\ModelNotFoundException;
use Lsr\Orm\ModelRepository;
use Nette\Caching\Cache as NetteCache;

/**
 * The results of a tournament match after its stored game changed: score, place and points of its teams, and the
 * standings of the tournament. What the game data extension does when a legacy game is saved.
 */
final readonly class StoredMatchResults
{
    public function __construct(
        private GameViews          $games,
        private TournamentProvider $tournaments,
        private Cache              $cache,
    ) {
    }

    /**
     * The match as it is stored now, with its teams and tournament: what a change decides from, read after the other
     * writes of games ended. What was loaded or cached before is left.
     *
     * @throws ModelNotFoundException
     */
    public function read(int $match): TournamentGame {
        $this->forgetCached();
        foreach ([TournamentGame::class, GameTeam::class, TournamentTeam::class, Tournament::class] as $model) {
            ModelRepository::clearInstances($model);
        }

        return TournamentGame::get($match);
    }

    /**
     * Forget what was read of a match and its tournament. A change calls it again after it committed: a page read
     * meanwhile cached what was there before.
     */
    public function forget(TournamentGame $match): void {
        $this->forgetCached();
        $match->clearCache();
        $this->tournaments->cleanTournamentCache($match->tournament);
    }

    private function forgetCached(): void {
        $tags = [];
        foreach ([TournamentGame::TABLE, GameTeam::TABLE, TournamentTeam::TABLE, Tournament::TABLE] as $table) {
            array_push($tags, $table, $table . '/query', 'sql/' . $table);
        }
        $this->cache->clean([NetteCache::Tags => $tags]);
    }

    /**
     * A game that is no match is left alone.
     *
     * @return TournamentGame|null The match of the game
     */
    public function update(string $code): ?TournamentGame {
        $match = TournamentGame::query()->where('[code] = %s', $code)->first(false);
        $game = $match === null ? null : $this->games->byCode($code);
        $mode = $game?->mode;
        if ($match === null || $game === null || $mode === null) {
            return null;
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

        return $match;
    }

    public function standings(TournamentGame $match): void {
        $this->tournaments->recalcTeamPoints($match->tournament);
        $this->forget($match);
    }
}
