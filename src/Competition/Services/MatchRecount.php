<?php

declare(strict_types=1);

namespace App\Competition\Services;

use App\Competition\Dto\LaterDraw;
use App\Competition\Dto\RecountedMatch;
use App\Competition\Dto\TournamentRecount;
use App\Competition\Models\Game as TournamentGame;
use App\Competition\Models\GameTeam;
use App\Competition\Models\MultiProgression;
use App\Competition\Models\Progression;
use App\Competition\Models\Team;
use App\Competition\Models\Tournament;
use App\Game\Application\Edit\HandResults;
use App\Game\Application\GameWriteLock;
use App\Game\Application\UnifiedGamesSwitch;
use App\Game\Application\View\GameViews;
use App\Game\Application\View\TeamView;
use App\Game\Domain\Scoring\MatchOutcome;
use App\GameModels\Factory\GameFactory;
use Lsr\Db\DB;
use Lsr\Orm\Exceptions\ModelNotFoundException;
use Lsr\Orm\ModelRepository;
use RuntimeException;
use Throwable;

/**
 * Matches of two teams stored as a draw although their games have a winner: an import gave every such match a draw
 * (`tournament:recount`). Only the points of those matches and the standings counted from them change. Later rounds
 * are never drawn again.
 */
final readonly class MatchRecount
{
    public function __construct(
        private UnifiedGamesSwitch $unified,
        private GameViews          $games,
        private TournamentProvider $tournaments,
        private StoredMatchResults $results,
        private GameWriteLock      $lock,
    ) {
    }

    /**
     * Reads only.
     *
     * @return list<TournamentRecount> The tournaments with a match to tell about, the oldest first
     */
    public function find(?int $tournament = null): array {
        $query = Tournament::query()->where('[teams_in_game] = 2')->orderBy('start');
        if ($tournament !== null) {
            $query->where('[id_tournament] = %i', $tournament);
        }

        $found = [];
        foreach ($query->get() as $model) {
            $matches = [];
            foreach ($model->getGames() as $match) {
                $recounted = $this->match($match);
                if ($recounted !== null) {
                    $matches[] = $recounted;
                }
            }
            if ($matches !== []) {
                $found[] = new TournamentRecount($model, $matches, $this->laterDraws($model, $matches));
            }
        }

        return $found;
    }

    /**
     * Stores the right points of the matches that are not left as they are, and counts the standings again. Every
     * match is read again first: one whose game code, scores or points changed since it was listed is left.
     *
     * @param list<TournamentRecount> $found
     *
     * @return list<RecountedMatch> The listed matches left because they changed
     *
     * @throws Throwable Nothing is stored then
     */
    public function write(array $found): array {
        /** @var list<TournamentGame> $read */
        $read = [];
        try {
            // On the unified tables no import and no change by hand may write a game meanwhile
            if ($this->unified->enabled) {
                return $this->lock->write(function () use ($found, &$read): array {
                    return $this->store($found, $read);
                });
            }
            DB::getConnection()->begin();
            try {
                $changed = $this->store($found, $read);
                DB::getConnection()->commit();
            } catch (Throwable $e) {
                DB::getConnection()->rollback();
                throw $e;
            }

            return $changed;
        } finally {
            // After the commit: a page read before it cached the old points again
            foreach ($read as $match) {
                $this->results->forget($match);
            }
        }
    }

    /**
     * @param list<TournamentRecount> $found
     * @param list<TournamentGame>    $read  Gets every match read, for its caches to be forgotten
     *
     * @return list<RecountedMatch> As {@see self::write()}
     */
    private function store(array $found, array &$read): array {
        $ids = [];
        foreach ($found as $recount) {
            foreach ($recount->matches as $match) {
                if ($match->kept === null) {
                    $ids[] = (int) $match->match->id;
                }
            }
        }
        if ($ids === []) {
            return [];
        }
        // Held until the commit, and taken before the first plain read of the transaction: what is read next is what
        // is stored, and nothing changes it before the points are
        foreach ([TournamentGame::TABLE, GameTeam::TABLE] as $table) {
            DB::getConnection()->query('SELECT [id_game] FROM %n WHERE [id_game] IN %in FOR UPDATE', $table, $ids);
        }
        // Nothing loaded for the list decides what is stored
        ModelRepository::clearInstances();

        $changed = [];
        foreach ($found as $recount) {
            $tournament = null;
            foreach ($recount->matches as $listed) {
                if ($listed->kept !== null) {
                    continue;
                }
                try {
                    $match = $this->results->read((int) $listed->match->id);
                } catch (ModelNotFoundException) {
                    $changed[] = $listed;
                    continue;
                }
                $read[] = $match;
                $now = $this->match($match);
                if ($now === null || ! $listed->sameAs($now)) {
                    $changed[] = $listed;
                    continue;
                }
                foreach ($now->slots as [$slot, $points]) {
                    $slot->points = $points;
                    if ( ! $slot->save()) {
                        throw new RuntimeException(sprintf('The points of match #%d were not stored.', $match->id));
                    }
                }
                $tournament = $match->tournament;
            }
            if ($tournament !== null) {
                $this->tournaments->recalcTeamPoints($tournament);
            }
        }

        return $changed;
    }

    /**
     * @return RecountedMatch|null Null when the match has nothing wrong: not a played match of two teams stored as a
     *                             draw, or its game is a draw
     */
    private function match(TournamentGame $match): ?RecountedMatch {
        if ($match->code === null) {
            return null;
        }
        $slots = [];
        $draw = $match->tournament->points->draw;
        foreach ($match->teams as $slot) {
            if ($slot->team === null || $slot->points !== $draw) {
                return null;
            }
            $slots[] = $slot;
        }
        if (count($slots) !== 2) {
            return null;
        }

        $kept = static fn (string $why): RecountedMatch => new RecountedMatch(
            $match,
            [[$slots[0], $draw], [$slots[1], $draw]],
            $why,
        );

        $game = $this->game($match->code);
        if ($game === null) {
            return $kept('its game is not stored');
        }
        if ( ! $game['mode']) {
            return $kept('its game has no mode to tell the winner by');
        }
        if ($game['winner'] === false) {
            return null;
        }
        foreach ($slots as $slot) {
            $scores = $game['scores'][$slot->team->id ?? 0] ?? null;
            if ($scores === null) {
                return $kept('a team of the match is not in its game');
            }
            if ($slot->score !== null && ! in_array($slot->score, $scores, true)) {
                return $kept('the score of the match is not the one of its game: typed by hand, or the game changed');
            }
            if (isset($game['typed'][$slot->id ?? 0])) {
                return $kept('results typed by the staff');
            }
        }
        if ( ! isset($game['scores'][$game['winner'] ?? 0])) {
            return $kept('the winner of the game is no team of the match');
        }

        $points = $match->tournament->points;
        $right = array_map(
            static fn (GameTeam $slot): array => [
                $slot,
                $points->for($slot->team?->id === $game['winner'] ? MatchOutcome::Win : MatchOutcome::Loss),
            ],
            $slots,
        );
        if ($right[0][1] === $draw && $right[1][1] === $draw) {
            return null;
        }

        return new RecountedMatch($match, $right);
    }

    /**
     * The stored game of a code, from the game tables in use.
     *
     * @return array{
     *     mode:bool,
     *     winner:int|null|false,
     *     scores:array<int,list<int>>,
     *     typed:array<int,mixed>
     * }|null `winner` is the tournament team the mode says won, null for a team outside the tournament, false for a
     *        draw; `scores` are the scores of the game's tournament teams, without and with their bonus
     */
    private function game(string $code): ?array {
        if ($this->unified->enabled) {
            $game = $this->games->byCode($code);
            if ($game === null) {
                return null;
            }
            $win = $game->mode?->getWin($game);
            $scores = [];
            foreach ($game->teams as $team) {
                if ($team->tournamentTeamId !== null) {
                    $scores[$team->tournamentTeamId] = [$team->score, $team->getScore()];
                }
            }

            return [
                'mode'   => $game->mode !== null,
                'winner' => $win === null ? false : ($win instanceof TeamView ? $win->tournamentTeamId : null),
                'scores' => $scores,
                'typed'  => HandResults::match($game->domain),
            ];
        }

        $game = GameFactory::getByCode($code);
        if ($game === null) {
            return null;
        }
        $win = $game->mode?->getWin($game);
        $scores = [];
        foreach ($game->teams as $team) {
            /** @var Team|null $tournamentTeam */
            $tournamentTeam = $team->tournamentTeam ?? null;
            if ($tournamentTeam?->id !== null) {
                $scores[$tournamentTeam->id] = [$team->score, $team->getScore()];
            }
        }

        return [
            'mode'   => $game->mode !== null,
            'winner' => $win === null ? false : ($win->tournamentTeam ?? null)?->id,
            'scores' => $scores,
            'typed'  => [],
        ];
    }

    /**
     * The rounds whose teams the wrong points chose: a progression that would take other teams by the right ones, and
     * every progression from a group such a one filled.
     *
     * @param list<RecountedMatch> $matches
     *
     * @return list<LaterDraw>
     */
    private function laterDraws(Tournament $tournament, array $matches): array {
        /** @var array<int,array<int,int>> $correction Points by group and team */
        $correction = [];
        foreach ($matches as $match) {
            $group = $match->match->group?->id;
            if ($match->kept !== null || $group === null) {
                continue;
            }
            foreach ($match->slots as [$slot, $points]) {
                $team = (int) $slot->team?->id;
                $correction[$group][$team] = ($correction[$group][$team] ?? 0) + $points - (int) $slot->points;
            }
        }
        if ($correction === []) {
            return [];
        }

        $progressions = [...$tournament->getProgressions(), ...$tournament->getMultiProgressions()];
        $draws = [];
        /** @var array<int,true> $wrong Groups whose teams are not the right ones */
        $wrong = [];
        do {
            $found = false;
            foreach ($progressions as $key => $progression) {
                $draw = $this->laterDraw($progression, $correction, $wrong);
                if ($draw === null) {
                    continue;
                }
                $draws[] = $draw;
                $wrong[(int) $progression->to->id] = true;
                unset($progressions[$key]);
                $found = true;
            }
        } while ($found);

        return $draws;
    }

    /**
     * @param array<int,array<int,int>> $correction
     * @param array<int,true>           $wrong
     */
    private function laterDraw(Progression|MultiProgression $progression, array $correction, array $wrong): ?LaterDraw {
        $keys = $progression->getKeys();
        $seated = [];
        $played = 0;
        foreach ($progression->to->games as $game) {
            if ($game->code !== null) {
                ++$played;
            }
            foreach ($game->teams as $slot) {
                if ($slot->team !== null && in_array($slot->key, $keys, true)) {
                    $seated[(int) $slot->team->id] = $slot->team;
                }
            }
        }
        // Not drawn yet: it will take its teams from the right points once they are stored
        if ($seated === []) {
            return null;
        }

        $from = $progression instanceof Progression
            ? ($progression->from === null ? [] : [$progression->from])
            : iterator_to_array($progression->from);
        foreach ($from as $group) {
            if (isset($wrong[(int) $group->id])) {
                return new LaterDraw($progression->to, array_values($from), array_values($seated), null, $played);
            }
        }
        if (array_intersect_key($correction, array_flip(array_map(static fn ($group): int => (int) $group->id, $from))) === []) {
            return null;
        }

        $stored = $this->tournaments->progressedTeamIds($progression);
        $right = $this->tournaments->progressedTeamIds($progression, $correction);
        if (self::sameTeams($stored, $right) || self::sameTeams(array_keys($seated), $right)) {
            return null;
        }

        return new LaterDraw(
            $progression->to,
            array_values($from),
            array_values($seated),
            array_values(array_map(static fn (int $id): Team => Team::get($id), $right)),
            $played,
        );
    }

    /**
     * @param array<int> $first
     * @param array<int> $second
     */
    private static function sameTeams(array $first, array $second): bool {
        sort($first);
        sort($second);

        return $first === $second;
    }
}
