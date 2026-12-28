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
 *
 * @phpstan-type Memory array{
 *     sent:array<string,CurrentGame>,ended:list<string>,cancelled:array<string,array{file:int,start:int}>
 * }
 */
final readonly class CurrentGames
{
    /**
     * What LAC remembers itself, in one value so that asking costs one query at most: `sent`, the game it last loaded on
     * a console of each system, `ended`, the loads that are on a console no more (their result is in, or there is none
     * to come), and `cancelled`, the loads given up before they started. Cancelling gives up what was there, not the
     * load: by load, `file` and `start` are the latest times a load file and a start of it may have to be the given up
     * ones ({@see givenUp()}). Both keep the last {@see KEPT_ENDED}.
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
            $playing = $this->file($system . '-game-started', $memory);
            $loaded = $this->file($system . '-game-loaded', $memory);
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
        $playing = $this->file($system . '-game-started', $memory);
        $since = $playing?->start === null ? null : time() - $playing->start->getTimestamp();
        if ($since !== null && $since >= 0 && $since <= $startedFor) {
            return ['ended' => [], 'clock' => false];
        }
        $loaded = $this->file($system . '-game-loaded', $memory);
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
        $loadedId = $loaded === null ? null : DibiLoadSnapshots::loadId($loaded->getMeta());
        $given = array_values(array_filter([$countdown, $loadedId, $sent?->loadId]));
        if ($given === []) {
            return ['ended' => [], 'clock' => false];
        }

        $now = time();
        // After LAC's own stop the file of a start may still be on its way
        $mark = ['file' => $now, 'start' => $armedSince === null ? $now + self::COUNTDOWN : 0];
        $marks = array_fill_keys($given, $mark);
        // What the console has shown goes by the console's own times, whatever its clock says
        if ($loadedId !== null) {
            $marks[$loadedId]['file'] = max($now, $loaded?->fileTime?->getTimestamp() ?? 0);
        }
        if ($countdown !== null && $playing?->start !== null) {
            $marks[$countdown]['start'] = $playing->start->getTimestamp();
        }
        $memory = $this->memory();
        $memory['cancelled'] = array_slice(
            [...array_diff_key($memory['cancelled'], $marks), ...$marks],
            -self::KEPT_ENDED,
        );
        Info::set(self::MEMORY, $memory);

        return ['ended' => $given, 'clock' => $armedSince === null || $countdown !== null];
    }

    /**
     * @param array<string,mixed>    $meta  Of a game on a console
     * @param DateTimeInterface|null $start The start its file says
     *
     * @return bool This start of the game was given up before it came: the console will say no more of it
     * @throws Throwable
     */
    public function wasCancelled(array $meta, ?DateTimeInterface $start): bool {
        return $start !== null && self::givenUp($this->memory(), DibiLoadSnapshots::loadId($meta), $start, null);
    }

    /**
     * The one rule of a cancelled load, for the games on the consoles and for the clock: a start or a load file that
     * was there when it was given up is over, a later one is another go at the same load.
     *
     * @param Memory                 $memory
     * @param DateTimeInterface|null $start The start of a game; null before it started
     * @param DateTimeInterface|null $file  Of a game that has not started: when its load file was written
     */
    private static function givenUp(array $memory, ?string $loadId, ?DateTimeInterface $start, ?DateTimeInterface $file): bool {
        $mark = $loadId === null ? null : $memory['cancelled'][$loadId] ?? null;
        if ($mark === null) {
            return false;
        }
        if ($start !== null) {
            return $start->getTimestamp() <= $mark['start'];
        }

        return $file !== null && $file->getTimestamp() <= $mark['file'];
    }

    /** @return array{int,int} For how long a loaded and a started game are shown, in seconds */
    private function times(): array {
        $env = $this->config->getConfig('ENV');

        return [(int) ($env['GAME_LOADED_TIME'] ?? 300), (int) ($env['GAME_STARTED_TIME'] ?? 1800)];
    }

    /**
     * @return Memory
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
            'cancelled' => array_filter($cancelled, static fn (mixed $mark) => isset($mark['file'], $mark['start'])),
        ];
    }

    /**
     * @param Memory $memory
     *
     * @return Game|null The game a file of the console told of, none of an ended load and none that was given up
     * @throws Throwable
     * @phpstan-ignore missingType.generics
     */
    private function file(string $key, array $memory): ?Game {
        $game = Info::read($key);
        if ( ! $game instanceof Game) {
            return null;
        }
        $loadId = DibiLoadSnapshots::loadId($game->getMeta());

        return in_array($loadId, $memory['ended'], true) || self::givenUp($memory, $loadId, $game->start, $game->fileTime)
            ? null
            : $game;
    }

    /** @param Memory $memory */
    private static function sent(array $memory, string $system): ?CurrentGame {
        $sent = $memory['sent'][$system] ?? null;

        return $sent !== null && ! in_array($sent->loadId, $memory['ended'], true)
            && ! self::givenUp($memory, $sent->loadId, null, $sent->loadedAt)
            ? $sent
            : null;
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
