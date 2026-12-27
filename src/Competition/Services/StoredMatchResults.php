<?php

declare(strict_types=1);

namespace App\Competition\Services;

use App\Competition\Models\Game as TournamentGame;
use App\Competition\Models\GameTeam;
use App\Competition\Models\Team as TournamentTeam;
use App\Competition\Models\Tournament;
use App\Game\Application\Edit\HandResults;
use App\Game\Application\Edit\Scoresheets;
use App\Game\Application\View\GameView;
use App\Game\Application\View\GameViews;
use App\Game\Application\View\ModeView;
use App\Game\Application\View\TeamView;
use App\Game\Domain\Scoring\MatchOutcomes;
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
     * A game that is no match is left alone. Results the staff corrected on the match stay, also those of a team of the
     * match that no team of the game is paired with.
     *
     * @return TournamentGame|null The match of the game
     */
    public function update(string $code): ?TournamentGame {
        $match = TournamentGame::query()->where('[code] = %s', $code)->first(false);
        $game = $match === null ? null : $this->games->byCode($code);
        if ($match === null || $game === null) {
            return null;
        }
        $counted = $game->mode === null ? [] : $this->counted($match, $game, $game->mode);
        $typed = HandResults::match($game->domain);
        if ($counted === [] && $typed === []) {
            return null;
        }
        foreach ($match->teams as $slot) {
            $id = (int) $slot->id;
            if (isset($counted[$id])) {
                [$slot->position, $slot->score, $slot->points] = $counted[$id];
            }
            if (isset($typed[$id])) {
                [$slot->score, $slot->points] = [$typed[$id]['score'], $typed[$id]['points']];
            }
            if (isset($counted[$id]) || isset($typed[$id])) {
                $slot->save();
            }
        }
        $this->standings($match);

        return $match;
    }

    /**
     * What the game gives each team of the match that one of its teams is paired with.
     *
     * @return array<int,array{int,int,int}> Place, score and points by the id of the team of the match
     */
    private function counted(TournamentGame $match, GameView $game, ModeView $mode): array {
        $sheet = Scoresheets::of($game->domain);
        $winner = $mode->getWin($game);
        $teams = [];
        $won = null;
        $byHand = false;
        foreach ($game->domain->teams() as $team) {
            foreach ($match->teams as $slot) {
                if ($slot->team === null || $team->tournamentTeamId !== $slot->team->id) {
                    continue;
                }
                $key = Scoresheets::key($team);
                $teams[(int) $slot->id] = ['position' => $team->position, 'score' => $sheet->total($key)];
                $byHand = $byHand || $sheet->teams[$key]->handPosition !== null;
                if ($winner instanceof TeamView && $winner->color === $team->color) {
                    $won = (int) $slot->id;
                }
            }
        }
        // A winner that is no team of the match leaves every team of it beaten
        $won ??= $winner === null ? null : 0;
        $counted = [];
        foreach (MatchOutcomes::of($match->tournament->teamsInGame, $teams, $won, $byHand) as $id => $outcome) {
            $counted[$id] = [$teams[$id]['position'], $teams[$id]['score'], $match->tournament->points->for($outcome)];
        }

        return $counted;
    }

    public function standings(TournamentGame $match): void {
        $this->tournaments->recalcTeamPoints($match->tournament);
        $this->forget($match);
    }
}
