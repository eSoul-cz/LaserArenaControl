<?php

declare(strict_types=1);

namespace App\Groups\Infrastructure;

use App\Core\Info;
use App\Game\Infrastructure\DibiLoadSnapshots;
use App\GameModels\Factory\GameFactory;
use App\GameModels\Game\Game;
use Lsr\Core\Config;
use Lsr\Lg\Results\Enums\GameModeType;
use Throwable;

/**
 * The games on the consoles right now, as the import left them (`<system>-game-loaded`, `<system>-game-started`), for
 * as long as the new game page shows them as such.
 */
final readonly class CurrentGames
{
    public function __construct(private Config $config) {
    }

    /**
     * @return list<CurrentGame> The playing game before the loaded one of each system
     * @throws Throwable When a state cannot be read: that is not the same as no game
     */
    public function all(): array {
        $env = $this->config->getConfig('ENV');
        $loadedFor = (int) ($env['GAME_LOADED_TIME'] ?? 300);
        $startedFor = (int) ($env['GAME_STARTED_TIME'] ?? 1800);
        $now = time();

        $games = [];
        foreach (GameFactory::getSupportedSystems() as $system) {
            $playing = $this->read($system . '-game-started');
            if ($playing !== null && $playing->start !== null && $now - $playing->start->getTimestamp() <= $startedFor) {
                $games[] = $this->current($playing, $system, 'playing');
            } else {
                $playing = null;
            }
            $loaded = $this->read($system . '-game-loaded');
            if (
                $loaded !== null && $loaded->fileTime !== null && $now - $loaded->fileTime->getTimestamp() <= $loadedFor
                // Not the file of the game that is playing already
                && ($playing === null || $loaded->fileTime > $playing->start)
            ) {
                $games[] = $this->current($loaded, $system, 'loaded');
            }
        }

        return $games;
    }

    /** @phpstan-ignore missingType.generics */
    private function read(string $key): ?Game {
        $game = Info::read($key);

        return $game instanceof Game ? $game : null;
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
