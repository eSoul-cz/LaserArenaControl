<?php

declare(strict_types=1);

namespace App\Services\LaserLiga;

use App\Competition\Models\Tournament;
use App\Competition\Services\TournamentProvider;
use App\Game\Application\Edit\HandResults;
use App\Game\Application\GameWriteBusy;
use App\Game\Application\LegacyFormat\LegacyGameData;
use App\Game\Application\Query\GameFilter;
use App\Game\Application\Query\GameReader;
use App\Game\Application\Query\StoredGame;
use App\Game\Infrastructure\DibiLigaState;
use App\GameModels\Game\Lasermaxx\Game as LegacyGame;
use App\Services\FeatureConfig;
use App\Services\LaserLiga\Outbox\LaserLigaOutbox;
use GuzzleHttp\Exception\GuzzleException;
use JsonException;
use Lsr\Db\Connection;
use Lsr\LgDomain\Game\Game;
use Lsr\ObjectValidation\Exceptions\ValidationException;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Sends games of the unified tables to LaserLiga, in the format of its v1 API: {@see LigaApi::syncGames()} for the
 * legacy models.
 */
final readonly class StoredGameSender
{
    public function __construct(
        private GameReader         $reader,
        private LegacyGameData     $data,
        private LigaApi            $api,
        private PlayerProvider     $players,
        private DibiLigaState      $state,
        private TournamentProvider $tournaments,
        private LaserLigaOutbox    $outbox,
        private FeatureConfig      $features,
        private Connection         $db,
        private ClockInterface     $clock,
        private LoggerInterface    $logger,
    ) {
    }

    /**
     * Send the stored games and mark those LaserLiga accepted. Codes without a game are ignored.
     *
     * @param list<string> $codes
     *
     * @return bool Whether every game is marked: false also for one that is not finished, which is not sent, and for one
     *              imported again while it was on its way, which stays to be sent
     */
    public function send(array $codes, ?float $timeout = null): bool {
        return $codes === [] || $this->sendAndMark($this->reader->find(new GameFilter(codes: $codes)), $timeout);
    }

    /**
     * Send the games right after their import, as the legacy import sent them, and mark them.
     * {@see LegacyGameData::ofImported()}
     *
     * @param list<LegacyGame<*, *>> $parsed The games as the parser read them, stored already
     */
    public function sendImported(array $parsed): bool {
        $byCode = [];
        foreach ($parsed as $game) {
            $byCode[$game->code] = $game;
        }

        return $byCode === []
            || $this->sendAndMark($this->reader->find(new GameFilter(codes: array_keys($byCode))), null, $byCode);
    }

    /**
     * Send the finished games, one request per system, without marking them as sent: the outbox marks them together with
     * its row. A player who registered the game on LaserLiga gets the account first.
     *
     * @param list<StoredGame> $games
     * @param array<string,LegacyGame<*, *>> $parsed The games as the parser read them, by code, for the send right after
     *                                               their import
     *
     * @return list<Game> Those LaserLiga accepted
     */
    public function deliver(array $games, ?float $timeout = null, array $parsed = []): array {
        $bySystem = [];
        foreach ($games as $stored) {
            if ($stored->game->isFinished($this->clock->now())) {
                $bySystem[$stored->game->system->value][] = $stored;
            }
        }

        $accepted = [];
        foreach ($bySystem as $system => $list) {
            $assigned = [];
            // Games with an account that could not be stored: they stay unsent, so that the next send stores it
            $unstored = [];
            foreach ($list as $stored) {
                $id = (int) $stored->game->id;
                $assigned[$id] = $this->assignAccounts($stored, $parsed === [], $unstored);
            }
            $data = $parsed === [] ? $this->data->ofAll($list, $assigned) : $this->data->ofImported($list, $parsed);
            if ( ! $this->api->postGames($system, $data, $timeout)) {
                continue;
            }
            foreach ($list as $stored) {
                if ( ! isset($unstored[(int) $stored->game->id])) {
                    $accepted[] = $stored->game;
                }
            }
            $this->sendTournaments($data);
        }

        return $accepted;
    }

    /**
     * Send a game again after it changed: it counts as not sent until LaserLiga accepted it. With the outbox on, it is
     * only queued.
     *
     * @return bool False when there is no such game, or it was to be sent now and was not
     */
    public function resend(string $code): bool {
        $stored = $this->reader->byCode($code);
        if ($stored === null) {
            return false;
        }
        $this->db->transaction(function () use ($stored): bool {
            $this->state->markSynced([$stored->game], null);
            if ($this->outbox->isEnabled()) {
                $this->outbox->enqueueGame($stored->game->code);
            }

            return true;
        });

        return $this->outbox->isEnabled()
            || ($this->features->isFeatureEnabled('liga') && $this->send([$code]));
    }

    /**
     * @param list<StoredGame> $games
     * @param array<string,LegacyGame<*, *>> $parsed
     */
    private function sendAndMark(array $games, ?float $timeout, array $parsed = []): bool {
        $marked = $this->state->markSynced($this->deliver($games, $timeout, $parsed), $this->clock->now());

        return count($marked) === count($games);
    }

    /**
     * Give the players of the game the accounts LaserLiga holds for them by vest, those of them that have none.
     *
     * @param bool $linked Whether the players of one name in a team are one entry: an account then belongs to every
     *                     vest of the entry, and only its first vest finds it
     * @param array<int,true> $unstored The games an account of which could not be stored, by id
     *
     * @return list<int> The vests of the player entries that got one now
     */
    private function assignAccounts(StoredGame $stored, bool $linked, array &$unstored): array {
        $assigned = [];
        try {
            $users = $this->api->getGameUsers($stored->game->code);
            if ($users === []) {
                return [];
            }
            $entries = $linked ? $this->data->entries($stored) : null;
            // A vest the staff gave to somebody else, or to nobody, has the account they set: LaserLiga still has the old one
            $byHand = HandResults::people($stored->game);
            foreach ($users as $vest => $userData) {
                $vests = $entries === null ? [(int) $vest] : $entries[(int) $vest] ?? null;
                if ($vests === null) {
                    continue;
                }
                // Every vest of the entry: a send before may have stored the account of some of them only
                $without = [];
                foreach ($vests as $member) {
                    $player = $stored->game->player($member);
                    if ($player !== null && $player->id !== null && $player->userId === null && ! isset($byHand[$member])) {
                        $without[] = $player;
                    }
                }
                if ($without === []) {
                    continue;
                }
                $user = $this->players->getPlayerObjectFromData($userData);
                if ( ! isset($user->id)) {
                    $user->save();
                }
                foreach ($without as $player) {
                    if ($user->id !== null) {
                        $player->userId = $user->id;
                        try {
                            $this->state->setAccount($stored->game, (int) $player->id, $user->id);
                        } catch (GameWriteBusy $e) {
                            $unstored[(int) $stored->game->id] = true;
                            $this->logger->warning('The account of a player was not stored.', ['exception' => $e]);
                        }
                    }
                }
                $assigned[] = $vests[0];
            }
        } catch (GuzzleException | ValidationException) {
        }

        return $assigned;
    }

    /**
     * A tournament whose match was sent goes too, so that LaserLiga has its standings.
     *
     * @param list<array<string,mixed>> $games
     */
    private function sendTournaments(array $games): void {
        $ids = [];
        foreach ($games as $game) {
            if (is_int($game['tournament'])) {
                $ids[$game['tournament']] = true;
            }
        }
        foreach (array_keys($ids) as $id) {
            try {
                $this->tournaments->syncGames(Tournament::get($id));
            } catch (JsonException | ValidationException $e) {
                bdump($e);
            }
        }
    }
}
