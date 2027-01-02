<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modes\CentralDefinitions;
use App\Modes\ConsoleExport;
use App\Modes\StylePlan;
use LogicException;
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
     * The console's styles after a `sync` of the plan, as the program writes it: deleted ones gone, only the named columns
     * of a style changed, a new style made from the first one, every value read back in its column's type.
     *
     * @param list<array<string, bool|int|string>> $styles
     *
     * @return list<array<string, bool|int|string>>
     */
    public static function synced(array $styles, StylePlan $plan): array {
        $byTitle = static fn (array $list): array => array_combine(array_map(static fn (array $style): string => mb_strtolower((string) $style['Title']), $list), $list);
        $console = $byTitle($styles);
        $written = $byTitle(array_map(static fn (array $style): array => ['Title' => $style['title']] + $style['settings'], $plan->styles));
        $removed = array_map(mb_strtolower(...), $plan->remove);
        if (array_intersect(array_keys($written), $removed) !== []) {
            throw new LogicException('A style is both written and removed; the program refuses that.');
        }
        $source = $styles[0];
        $console = array_diff_key($console, array_flip($removed));
        foreach ($written as $key => $settings) {
            $style = $console[$key] ?? array_replace($source, ['Title' => $settings['Title'], 'HighScore' => 0]);
            unset($settings['Title']);
            foreach ($settings as $column => $value) {
                $style[$column] = match (true) {
                    is_bool($source[$column] ?? null) => $value === '1',
                    is_int($source[$column] ?? null)  => (int) $value,
                    default                           => $value,
                };
            }
            $console[$key] = $style;
        }

        return array_values($console);
    }

    /**
     * @param list<array<string, bool|int|string>> $styles
     */
    public static function export(array $styles): ConsoleExport {
        // The columns of the console's table
        $columns = array_values(array_unique(array_merge([], ...array_map('array_keys', $styles))));
        // A table: every style has every column
        $styles = array_map(static fn (array $style): array => $style + array_fill_keys($columns, null), $styles);

        return ConsoleExport::fromArray(['format' => ConsoleExport::FORMAT, 'arena' => 'test', 'system' => 'evo6', 'columns' => $columns, 'styles' => $styles]);
    }
}
