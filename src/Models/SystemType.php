<?php

declare(strict_types=1);

namespace App\Models;

use App\GameModels\Game\Lasermaxx\Evo5\Game;

enum SystemType: string
{
    case EVO5       = 'evo5';
    case EVO6       = 'evo6';
    case LASERFORCE = 'laserforce';

    public function getReadableName(): string {
        return match ($this) {
            self::EVO5       => 'LaserMaxx EVO5',
            self::EVO6       => 'LaserMaxx EVO6',
            self::LASERFORCE => 'Laserforce',
        };
    }

    /**
     * Whether the program on the console PC (`lac-agent`) can drive a console of this type; it can listen to others.
     */
    public function controllableByProgram(): bool {
        return $this === self::EVO5 || $this === self::EVO6;
    }

    /**
     * Whether its console tells hits and powers while a game is played. An EVO-5 says only when a game is set up,
     * starts and ends: there is no live score to show for it.
     */
    public function sendsLiveHits(): bool {
        return $this !== self::EVO5;
    }

    public function isActive(): bool {
        return match ($this) {
            self::EVO5, self::EVO6 => true,
            self::LASERFORCE       => false,
        };
    }

    /**
     * @return string[]
     */
    public function getColors(): array {
        $game = $this->getGameClass();
        if ( ! method_exists($game, 'getTeamColors')) {
            return [];
        }
        return $game::getTeamColors();
    }

    /**
     * @return class-string<Game|\App\GameModels\Game\Lasermaxx\Evo6\Game|\App\GameModels\Game\LaserForce\Game>
     */
    public function getGameClass(): string {
        return match ($this) {
            self::EVO5       => Game::class,
            self::EVO6 => \App\GameModels\Game\Lasermaxx\Evo6\Game::class,
            self::LASERFORCE => \App\GameModels\Game\LaserForce\Game::class,
        };
    }

    /**
     * @return string[]
     */
    public function getTeamNames(): array {
        $game = $this->getGameClass();
        if ( ! method_exists($game, 'getTeamNames')) {
            return [];
        }
        return $game::getTeamNames();

    }
}
