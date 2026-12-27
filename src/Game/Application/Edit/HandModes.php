<?php

declare(strict_types=1);

namespace App\Game\Application\Edit;

use App\Game\Infrastructure\LegacyModeMappingFile;
use App\GameModels\Factory\GameModeFactory;
use App\GameModels\Game\GameModes\AbstractMode;
use App\GameModels\Game\Lasermaxx\Evo6\GameModes\SensorTag;
use App\GameModels\Game\Lasermaxx\GameModes\ScoreBonusMode;
use Lsr\Lg\Results\Enums\GameModeType;
use Lsr\LgDomain\Game\Game;
use Lsr\LgDomain\Game\GameType;
use Lsr\LgDomain\Game\System;
use Lsr\LgDomain\Migration\LegacyModeMapping;
use Lsr\LgDomain\Migration\NoLegacyModeMapping;
use Psr\Log\LoggerInterface;
use ReflectionClass;

/**
 * The legacy modes of stored games. A mode an arena made itself has no class of its own: it counts by the kind of game
 * (team or solo) and by the base mode the arena's mode mapping (`LAC_MODE_MAPPING`) gives its number.
 */
final class HandModes
{
    /** The base modes of the modes that have a class */
    private const array CLASS_CODES = [
        'Deathmatch'      => 'dm',
        'TeamDeathmatch'  => 'tdm',
        'Tma'             => 'tma-team',
        'TmaSolo'         => 'tma-solo',
        'Survival'        => 'survival-solo',
        'TeamSurvival'    => 'survival-team',
        'M100Naboju'      => 'naboje-solo',
        'Zakladny'        => 'zakladny',
        'CSGO'            => 'csgo',
        'Barvicky'        => 'barvicky',
        'Apokalypsa'      => 'apokalypsa',
        'KamenNuzkyPapir' => 'knp',
        'Revolver'        => 'revolver-solo',
        'TeamRevolver'    => 'revolver-team',
        'Gladiator'       => 'gladiator',
    ];

    private ?LegacyModeMapping $mapping = null;

    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly string          $mappingFile = '',
    ) {
    }

    /**
     * The mode object of a stored game: of its number, or else the one its title has, as the import finds it.
     */
    public function modeOf(Game $game, ?int $number): AbstractMode {
        return $number === null
            ? GameModeFactory::find($game->modeName ?? '', GameModeType::from($game->type->value), $game->system->value)
            : GameModeFactory::getById($number, ['system' => $game->system->value]) ?? GameModeFactory::find(
                $game->modeName ?? '',
                GameModeType::from($game->type->value),
                $game->system->value,
            );
    }

    public function of(AbstractMode $mode, System $system): HandMode {
        $code = ($mode->id === null ? null : $this->mapping()->resolve($system, null, $mode->id)?->modeCode)
            ?? self::CLASS_CODES[new ReflectionClass($mode)->getShortName()]
            ?? null;

        $needsAmmo = match (true) {
            $mode instanceof SensorTag => false,
            $mode instanceof ScoreBonusMode, str_starts_with($code ?? '', 'survival-') => true,
            default => null,
        };

        return new HandMode($mode->id, GameType::from($mode->type->value), $code, $needsAmmo);
    }

    /**
     * The catalogue code a game keeps in a mode set by hand. Without one, the title of the game decides whether players
     * change colour, so a title of such a mode must not stay the last word.
     */
    public static function catalogueCode(Game $game, HandMode $mode): ?string {
        if ($mode->code !== null) {
            return $mode->code;
        }
        if ($game->modeName !== null && preg_match(Game::COLOUR_CHANGING_TITLE, $game->modeName) === 1) {
            return $mode->type->isSolo() ? 'dm' : 'tdm';
        }

        return null;
    }

    private function mapping(): LegacyModeMapping {
        if ($this->mapping !== null) {
            return $this->mapping;
        }
        $mapping = LegacyModeMappingFile::loadOrNone($this->mappingFile, $this->logger);
        // A file that could not be read is tried again: a long-running worker must not keep the failure
        if ($this->mappingFile === '' || ! $mapping instanceof NoLegacyModeMapping) {
            $this->mapping = $mapping;
        }

        return $mapping;
    }
}
