<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modes\CentralDefinitions;
use App\Modes\ConsoleExport;
use Lsr\LgDomain\Game\System;
use Lsr\LgDomain\Mode\GameMode;
use Lsr\LgDomain\Mode\ModeResolver;
use Lsr\LgDomain\Mode\Pod\PodLayout;
use Lsr\LgDomain\Mode\Pod\PodRole;
use Lsr\LgDomain\Mode\Pod\PodSlot;
use Lsr\LgDomain\Mode\Setting\StandardSettings;

/**
 * An EVO-6 console that does not exist, with the release's modes: its pods and styles built as LAC would write them.
 */
final class InventedConsole
{
    /**
     * @return array<string, GameMode> The release's modes
     */
    public static function modes(): array {
        static $modes = null;

        return $modes ??= CentralDefinitions::fromFile(ROOT . 'config/modes/central.json')->modes;
    }

    /**
     * A small hall pod, an extra one and the two base pods; the console numbers "off" 3, the mine 5 and the capture
     * base 9.
     */
    public static function pods(): PodLayout {
        $types = [0 => 3, 1 => 5, 4 => 4, 8 => 9];
        $slots = [
            new PodSlot(0, 'Unnamed Unit', installed: false),
            new PodSlot(1, 'Sal', role: PodRole::Mine, types: $types),
            new PodSlot(2, 'Extra', role: PodRole::Bonus, types: $types),
            new PodSlot(3, 'Mina nahore', role: PodRole::BaseTop, types: $types),
            new PodSlot(4, 'Mina dole', role: PodRole::BaseBottom, types: $types),
        ];
        for ($i = 5; $i < PodLayout::SLOTS; $i++) {
            $slots[] = new PodSlot($i, 'Unnamed Unit', installed: false);
        }

        return new PodLayout($slots);
    }

    /**
     * @param array<string, bool|int|string> $adjustments Changes for one game
     * @param array<string, bool|int|string> $columns     Columns the console holds otherwise
     *
     * @return array<string, bool|int|string>
     */
    public static function style(string $title, string $mode, ?string $preset = null, array $adjustments = [], array $columns = []): array {
        $resolved = new ModeResolver(StandardSettings::schema())
            ->resolve(self::modes()[$mode], System::Evo6, $preset, $adjustments, self::pods());

        return [...$resolved->columns, ...$columns, 'Title' => $title];
    }

    /**
     * @param list<array<string, bool|int|string>> $styles
     */
    public static function export(array $styles): ConsoleExport {
        // The columns of a whole reading: a style that lacks one of them was read only in part
        $columns = array_values(array_unique(array_merge([], ...array_map('array_keys', $styles))));

        return ConsoleExport::fromArray(['format' => ConsoleExport::FORMAT, 'arena' => 'test', 'system' => 'evo6', 'columns' => $columns, 'styles' => $styles]);
    }
}
