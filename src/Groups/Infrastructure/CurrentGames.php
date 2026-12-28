<?php

declare(strict_types=1);

namespace App\Groups\Infrastructure;

use App\Core\Info;
use App\Game\Infrastructure\DibiLoadSnapshots;
use App\GameModels\Factory\GameFactory;
use App\GameModels\Game\Game;
use DateTimeInterface;
use Lsr\Core\Config;
use Lsr\Lg\Results\Enums\GameModeType;
use Throwable;

/**
 * The games on the consoles right now, as the import left them (`<system>-game-loaded`, `<system>-game-started`), for
 * as long as the new game page shows them as such.
 *
 * The console writes its file some seconds after a load and after a start, and the file comes to LAC later still, so
 * LAC also remembers what it loaded itself. A console says nothing of a game cancelled before it started: its last
 * file stays, and the stop is what ends it.
 */
final readonly class CurrentGames
{
    /**
     * What LAC remembers itself, in one value so that asking costs one query at most: `sent`, the game it last loaded on
     * a console of each system, `ended`, the loads that are on a console no more (their result is in, or they were
     * cancelled), and `cancelled`, for the clock of the pages: by load, the latest start a game of it may have to be the
     * one that was given up. Both lists keep the last {@see KEPT_ENDED}.
     */
    public const string MEMORY = 'groups-consoles';
    private const int KEPT_ENDED = 20;
    /** A countdown is some 20 s, seconds: a start on its way at a stop begins at the latest this long after it */
    private const int COUNTDOWN = 25;

    public function __construct(private Config $config) {
    }

    /**
     * @param bool $forNewGroup Making a group of the game: a loaded game counts for as long as a started one, since
     *                          the console may still start it
     *
     * @return list<CurrentGame> The playing game before the loaded one of each system
     * @throws Throwable When a state cannot be read: that is not the same as no game
     */
    public function all(bool $forNewGroup = false): array {
        [$loadedFor, $startedFor] = $this->times();
        if ($forNewGroup) {
            $loadedFor = $startedFor;
        }
        $now = time();
        $memory = $this->memory();

        $games = [];
        foreach (GameFactory::getSupportedSystems() as $system) {
            $playing = $this->file($system . '-game-started', $memory['ended']);
            $loaded = $this->file($system . '-game-loaded', $memory['ended']);
            $sent = self::sent($memory, $system);
            if ($playing !== null && ($playing->start === null || $now - $playing->start->getTimestamp() > $startedFor)) {
                $playing = null;
            }
            if ($playing !== null) {
                $games[] = $this->current($playing, $system, 'playing');
            }

            if (
                $loaded !== null && ($loaded->fileTime === null || $now - $loaded->fileTime->getTimestamp() > $loadedFor
                // The file of the game that is playing already
                || ($playing !== null && $loaded->fileTime <= $playing->start))
            ) {
                $loaded = null;
            }
            // What LAC sent the console and no file tells of yet; while a game plays, the console takes no load
            if (
                $playing === null && $sent?->loadedAt !== null && $now - $sent->loadedAt->getTimestamp() <= $loadedFor
                && ($loaded === null || $sent->loadedAt->getTimestamp() > self::loadTime($loaded))
            ) {
                $games[] = $sent;
            } elseif ($loaded !== null) {
                $games[] = $this->current($loaded, $system, 'loaded');
            }
        }

        return $games;
    }

    /** LAC sent the game to a console */
    public function loaded(CurrentGame $game): void {
        $memory = $this->memory();
        $memory['sent'][$game->system] = $game;
        Info::set(self::MEMORY, $memory);
    }

    /** The result of the load is in, or there is none to come */
    public function ended(string ...$loadIds): void {
        $memory = $this->memory();
        $new = array_diff($loadIds, $memory['ended']);
        if ($new !== []) {
            $memory['ended'] = array_slice([...$memory['ended'], ...$new], -self::KEPT_ENDED);
            Info::set(self::MEMORY, $memory);
        }
    }

    /**
     * The console of the system was told to stop, or says it stands by: a game that did not start will not be played.
     * A game under way is left for its result to end it.
     *
     * @param int|null $armedSince Of a console that stands by again: when it turned armed, by LAC's clock. It may be
     *                             between two loads, the next game sent already, so only what was there by then is given
     *                             up, and the countdown it showed. Null is LAC's own stop, which gives up everything.
     *
     * @return array{ended:list<string>,clock:bool} The loads given up, and whether a clock of the pages may have to stop:
     *                                             see {@see wasCancelled()}
     *
     * @throws Throwable
     */
    public function cancel(string $system, ?int $armedSince = null): array {
        [, $startedFor] = $this->times();
        $memory = $this->memory();
        $playing = $this->file($system . '-game-started', $memory['ended']);
        $since = $playing?->start === null ? null : time() - $playing->start->getTimestamp();
        if ($since !== null && $since >= 0 && $since <= $startedFor) {
            return ['ended' => [], 'clock' => false];
        }
        $loaded = $this->file($system . '-game-loaded', $memory['ended']);
        $sent = self::sent($memory, $system);
        if ($armedSince !== null) {
            if ($loaded !== null && self::loadTime($loaded) > $armedSince) {
                $loaded = null;
            }
            if ($sent !== null && $sent->loadedAt?->getTimestamp() > $armedSince) {
                $sent = null;
            }
        }
        $countdown = $playing === null ? null : DibiLoadSnapshots::loadId($playing->getMeta());
        $given = array_values(array_filter([
            $countdown,
            $loaded === null ? null : DibiLoadSnapshots::loadId($loaded->getMeta()),
            $sent?->loadId,
        ]));
        $this->ended(...$given);

        // A clock counts from the console's file of a start. What is given up is that start, not the load: the same one
        // may be started again, without a new load. After LAC's own stop the file of a start may still be on its way.
        $until = $armedSince === null ? array_fill_keys($given, time() + self::COUNTDOWN) : [];
        if ($countdown !== null && $playing?->start !== null) {
            $until[$countdown] = $playing->start->getTimestamp();
        }
        if ($until === []) {
            return ['ended' => $given, 'clock' => false];
        }
        $memory = $this->memory();
        $memory['cancelled'] = array_slice(
            [...array_diff_key($memory['cancelled'], $until), ...$until],
            -self::KEPT_ENDED,
        );
        Info::set(self::MEMORY, $memory);

        return ['ended' => $given, 'clock' => true];
    }

    /**
     * @param array<string,mixed> $meta  Of a game on a console
     * @param DateTimeInterface|null $start The start its file says
     *
     * @return bool This start of the game was given up before it came: the console will say no more of it
     * @throws Throwable
     */
    public function wasCancelled(array $meta, ?DateTimeInterface $start): bool {
        $loadId = DibiLoadSnapshots::loadId($meta);
        if ($loadId === null || $start === null) {
            return false;
        }
        $until = $this->memory()['cancelled'][$loadId] ?? null;

        return $until !== null && $start->getTimestamp() <= $until;
    }

    /** @return array{int,int} For how long a loaded and a started game are shown, in seconds */
    private function times(): array {
        $env = $this->config->getConfig('ENV');

        return [(int) ($env['GAME_LOADED_TIME'] ?? 300), (int) ($env['GAME_STARTED_TIME'] ?? 1800)];
    }

    /**
     * @return array{sent:array<string,CurrentGame>,ended:list<string>,cancelled:array<string,int>}
     * @throws Throwable
     */
    private function memory(): array {
        $memory = Info::read(self::MEMORY);
        $sent = is_array($memory) && is_array($memory['sent'] ?? null) ? $memory['sent'] : [];
        $ended = is_array($memory) && is_array($memory['ended'] ?? null) ? $memory['ended'] : [];
        $cancelled = is_array($memory) && is_array($memory['cancelled'] ?? null) ? $memory['cancelled'] : [];

        return [
            'sent'  => array_filter($sent, static fn (mixed $game) => $game instanceof CurrentGame),
            'ended' => array_values(array_filter($ended, is_string(...))),
            'cancelled' => array_filter($cancelled, is_int(...)),
        ];
    }

    /**
     * @param list<string> $ended
     *
     * @return Game|null The game a file of the console told of, none of an ended load
     * @throws Throwable
     * @phpstan-ignore missingType.generics
     */
    private function file(string $key, array $ended): ?Game {
        $game = Info::read($key);

        return $game instanceof Game && ! in_array(DibiLoadSnapshots::loadId($game->getMeta()), $ended, true) ? $game : null;
    }

    /** @param array{sent:array<string,CurrentGame>,ended:list<string>,cancelled:array<string,int>} $memory */
    private static function sent(array $memory, string $system): ?CurrentGame {
        $sent = $memory['sent'][$system] ?? null;

        return $sent !== null && ! in_array($sent->loadId, $memory['ended'], true) ? $sent : null;
    }

    /**
     * When LAC made the load of the game, by its own clock; the file's time for a game the console loaded itself.
     *
     * @phpstan-ignore missingType.generics
     */
    private static function loadTime(Game $game): int {
        $time = $game->getMeta()['loadTime'] ?? null;

        return is_numeric($time) ? (int) $time : $game->fileTime?->getTimestamp() ?? 0;
    }

    /** @phpstan-ignore missingType.generics */
    private function current(Game $game, string $system, string $state): CurrentGame {
        $players = [];
        foreach ($game->players->getAll() as $player) {
            $players[] = [
                'vest'  => (int) $player->vest,
                'name'  => $player->name,
                'color' => $player->team?->color,
                'code'  => $player->user?->getCode(),
            ];
        }
        $teams = [];
        foreach ($game->teams->getAll() as $team) {
            $teams[$team->color] = $team->name;
        }
        $meta = $game->getMeta();

        return new CurrentGame(
            $system . '-' . $state,
            $system,
            $state,
            $state === 'playing' ? $game->start : null,
            $game->fileTime,
            $game->getMode()?->getName() ?? $game->modeName ?? '',
            $game->gameType === GameModeType::SOLO,
            $game->group?->id,
            DibiLoadSnapshots::loadId($meta),
            $players,
            $teams,
        );
    }
}
