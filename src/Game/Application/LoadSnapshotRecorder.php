<?php

declare(strict_types=1);

namespace App\Game\Application;

use App\Game\Infrastructure\DibiLoadSnapshots;
use App\Game\Infrastructure\DibiModeCatalogue;
use App\Game\Infrastructure\LegacyModeMappingFile;
use App\Models\SystemType;
use App\Modes\ConsoleStyleStore;
use Lsr\LgDomain\Game\System;
use Lsr\LgDomain\Migration\LegacyModeMapping;
use Lsr\LgDomain\Mode\ModeResolver;
use Lsr\LgDomain\Mode\ResolvedMode;
use Lsr\LgDomain\Mode\Setting\StandardSettings;
use Lsr\Logging\Logger;
use Throwable;

/**
 * Keeps the settings of a loaded game.
 *
 * On a console LAC set up, the settings of every game are kept ({@see self::recordResolved()}). The legacy load names a
 * legacy mode: there it is kept only when switched on (`LAC_MODE_SNAPSHOT`, off by default), only for a style LAC wrote
 * to the console that is loaded (what a style somebody made by hand plays is not what the catalogue says), and only a mode the approved
 * mapping file names, and the catalogue holds, gets a snapshot: the settings of that catalogue mode and preset. Nothing
 * here ever stops or changes a load: a failure is logged.
 */
final class LoadSnapshotRecorder
{
    private ?LegacyModeMapping $mapping = null;

    public function __construct(
        private readonly DibiModeCatalogue $catalogue,
        private readonly DibiLoadSnapshots $loads,
        private readonly Logger            $logger,
        private readonly ConsoleStyleStore $styles,
        private readonly bool              $enabled = false,
        private readonly string            $mappingFile = '',
    ) {
    }

    /**
     * A console set up by LAC: the settings of the game are known as they are, whatever the switch says.
     *
     * @param array<string, mixed> $meta The meta data of the load file
     */
    public function recordResolved(array $meta, ResolvedMode $resolved): void {
        try {
            $loadId = DibiLoadSnapshots::loadId($meta);
            if ($loadId !== null) {
                $this->loads->record($loadId, $resolved->snapshot());
            }
        } catch (Throwable $e) {
            $this->logger->warning('The snapshot of a load was not stored.', ['exception' => $e]);
        }
    }

    /**
     * @param array<string, mixed> $meta The meta data of the load file
     */
    public function record(SystemType $systemType, array $meta, ?int $legacyModeId, int $systemId): void {
        if ( ! $this->enabled || $this->mappingFile === '') {
            return;
        }
        try {
            $loadId = DibiLoadSnapshots::loadId($meta);
            $title = $meta['mode'] ?? null;
            if ($loadId === null || ! is_string($title) || ! $this->styles->wrote($systemId, $title)) {
                return;
            }
            $system = System::from($systemType->value);
            $this->mapping ??= LegacyModeMappingFile::load($this->mappingFile);
            $match = $this->mapping->resolve($system, $title, $legacyModeId);
            if ($match === null) {
                return;
            }
            $mode = $this->catalogue->byCode($match->modeCode);
            if ($mode === null) {
                $this->logger->warning('The mapped mode is not in the catalogue.', ['mode' => $match->modeCode]);
                return;
            }
            $resolved = new ModeResolver(StandardSettings::schema())
                ->resolve($mode, $system, $match->presetCode, layout: $this->catalogue->layout());
            $this->loads->record($loadId, $resolved->snapshot());
        } catch (Throwable $e) {
            $this->logger->warning('The snapshot of a load was not stored.', ['exception' => $e]);
        }
    }
}
