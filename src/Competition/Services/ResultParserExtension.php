<?php

declare(strict_types=1);

namespace App\Competition\Services;

use App\Competition\Models\Game as TournamentGame;
use App\Competition\Models\GameTeam;
use App\Competition\Models\Player as TournamentPlayer;
use App\Competition\Models\Tournament;
use App\Core\Telemetry\Telemetry;
use App\Game\Domain\Scoring\MatchOutcomes;
use Lsr\Lg\Results\AbstractResultsParser;
use Lsr\Lg\Results\Interface\Models\GameInterface;
use Lsr\Lg\Results\Interface\ResultParserExtensionInterface;
use Lsr\Lg\Results\TeamCollection;
use Lsr\Orm\Exceptions\ModelNotFoundException;

class ResultParserExtension implements ResultParserExtensionInterface
{
    /**
     * @inheritDoc
     */
    public function parse(GameInterface $game, array $meta, AbstractResultsParser $parser): void {
        if ( ! empty($meta['tournament'])) {
            try {
                $logger = Telemetry::logger(LOG_DIR . 'results/', 'import');
                $logger->debug(
                    'Tournament parser extension started',
                    ['gameClass' => $game::class, 'tournament' => (int)$meta['tournament']],
                );
                $tournament = Tournament::get((int)$meta['tournament']);
                $group = $tournament->getGroup();
                $meta['group'] = $group->id;
                $game->group = $group;
                $group->clearCache();
                $game->tournamentGame = TournamentGame::get((int)$meta['tournament_game']);

                // The sorted teams of a game being parsed are an empty list: the ORM reads them before the first team is
                // there. The winner is read from a list made now, on a copy: the rest of the import keeps what it had.
                $finished = clone $game;
                $finished->teamsSorted = new TeamCollection($game->teams->query()->sortBy('score')->desc()->get());
                /** @var Team|null $win */
                $win = $game->mode?->getWin($finished);

                /** @var GameTeam[] $positions */
                $positions = [];
                foreach ($game->teams as $team) {
                    foreach ($game->tournamentGame->teams as $gameTeam) {
                        if (((int)($meta['t' . $team->color . 'tournament'] ?? 0)) !== $gameTeam->id) {
                            continue;
                        }
                        $gameTeam->score = $team->score;
                        $gameTeam->position = $team->position;
                        $gameTeam->color = $team->color;
                        if (isset($gameTeam->team)) {
                            $team->tournamentTeam = $gameTeam->team;
                        }
                        $positions[$gameTeam->position] = $gameTeam;
                        break;
                    }
                }

                ksort($positions);
                $teams = [];
                $winner = null;
                foreach ($positions as $position => $gameTeam) {
                    $id = (int) $gameTeam->id;
                    $teams[$id] = ['position' => $position, 'score' => (int) $gameTeam->score];
                    if ($win !== null && $win->color === $gameTeam->color) {
                        $winner = $id;
                    }
                }
                // A winner that is no team of the match leaves every team of it beaten
                $winner ??= $win === null ? null : 0;
                $outcomes = MatchOutcomes::of($tournament->teamsInGame, $teams, $winner);
                foreach ($positions as $gameTeam) {
                    $gameTeam->points = $tournament->points->for($outcomes[(int) $gameTeam->id]);
                }

                foreach ($game->players as $player) {
                    if (empty($meta['p' . $player->vest . 'tournament'])) {
                        continue;
                    }
                    $player->tournamentPlayer = TournamentPlayer::get((int)$meta['p' . $player->vest . 'tournament']);
                }

                $logger->debug('Tournament parser extension finished', ['tournament' => $tournament->id ?? null]);
            } catch (ModelNotFoundException) {
            }
        }
    }
}
