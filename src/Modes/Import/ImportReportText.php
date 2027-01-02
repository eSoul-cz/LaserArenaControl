<?php

declare(strict_types=1);

namespace App\Modes\Import;

use Lsr\LgDomain\Game\System;
use Lsr\LgDomain\Mode\GameMode;
use Lsr\LgDomain\Mode\Pod\PodLayout;
use Lsr\LgDomain\Mode\Setting\SettingDefinition;
use Lsr\LgDomain\Mode\Setting\SettingType;
use Lsr\LgDomain\Mode\Setting\StandardSettings;

/**
 * The import of a console's styles as a text a person reads before approving it.
 */
final class ImportReportText
{
    /** @var array<string, SettingDefinition> By console column */
    private array $columns = [];

    /** @param array<string, GameMode> $modes */
    public function __construct(private readonly array $modes) {
        foreach (StandardSettings::schema()->forSystem(System::Evo6) as $definition) {
            $this->columns[$definition->mapping(System::Evo6)->column ?? ''] = $definition;
        }
    }

    /**
     * @return list<string>
     */
    public function pods(PodLayout $layout): array {
        $lines = [];
        foreach ($layout->slots as $slot) {
            if ( ! $slot->installed) {
                continue;
            }
            $types = implode(', ', array_map(static fn (int $type, int $number): string => $type . ' => ' . $number, array_keys($slot->types), $slot->types));
            $lines[] = '  pod ' . $slot->index . ': ' . $slot->name . ', ' . ($slot->role->value ?? 'no role')
                       . ($types === '' ? '' : ', presets ' . $types);
        }

        return $lines === [] ? ['  no pods'] : $lines;
    }

    /**
     * @return list<string>
     */
    public function styles(ImportReport $report): array {
        $lines = [];
        $groups = [
            'Played as they are'                        => ImportStatus::Same,
            'Played with changes for one game'          => ImportStatus::Variation,
            'Not recognised, a person decides'          => ImportStatus::None,
            'Tournament styles, left alone'             => ImportStatus::Tournament,
        ];
        foreach ($groups as $heading => $status) {
            $styles = $report->withStatus($status);
            $lines[] = '';
            $lines[] = $heading . ': ' . count($styles);
            foreach ($styles as $style) {
                $lines[] = '  ' . $style->title . ($style->code === null ? '' : ' => ' . $this->game($style->code, $style->preset, $style->adjustments));
                if ($style->reason !== null) {
                    $lines[] = '      ' . $style->reason
                               . ($style->nearestCode === null ? '' : ' Nearest: ' . $this->game($style->nearestCode, $style->nearestPreset, $style->adjustments) . '.');
                }
                foreach ($style->differences as $difference) {
                    if ( ! $difference->harmless) {
                        $lines[] = '      ' . $this->difference($difference);
                    }
                }
                $harmless = count($style->differences) - $style->realDifferences();
                if ($harmless > 0) {
                    $lines[] = '      (and ' . $harmless . ' values that do nothing here, or pod names)';
                }
            }
        }
        $lines[] = '';
        $lines[] = 'Modes and named modes no style of the console plays as they are: ' . count($report->notOnConsole);
        foreach ($report->notOnConsole as $named) {
            $lines[] = '  ' . $this->game($named['code'], $named['preset']);
        }

        return $lines;
    }

    /**
     * The differences of the arena that approving keeps, with the style each comes from.
     *
     * @return list<string>
     */
    public function forks(ImportReport $report): array {
        $lines = [];
        foreach ($report->notKept as $code => $columns) {
            $lines[] = 'Not kept of ' . $this->game($code, null) . ', the mode cannot take the value the style has: ' . implode(', ', $columns) . '.';
        }
        if ($report->forks === []) {
            $lines[] = 'Differences of the arena to keep: none. A person says which style is the arena\'s version of a mode (--differences=mode=STYLE).';

            return $lines;
        }
        foreach ($report->forks as $code => $fork) {
            $lines[] = 'The arena\'s differences of ' . $this->game($code, null) . ', from the style ' . $report->forkSources[$code] . ':';
            foreach ($fork->settings as $key => $override) {
                $definition = StandardSettings::schema()->get($key);
                $lines[] = '  ' . $definition->label . ': ' . self::value($definition, $override->value);
            }
            foreach ($fork->advanced[System::Evo6->value] ?? [] as $column => $value) {
                $lines[] = '  ' . $column . ': ' . (is_bool($value) ? ($value ? 'on' : 'off') : $value);
            }
        }
        $lines[] = 'Differences of pods are not kept: pods are set on the pods page.';

        return $lines;
    }

    /**
     * @param array<string, bool|int|string> $adjustments
     */
    private function game(string $code, ?string $preset, array $adjustments = []): string {
        $mode = $this->modes[$code] ?? null;
        $name = $mode->name ?? $code;
        if ($preset !== null) {
            $name .= ' / ' . ($mode->presets[$preset]->name ?? $preset);
        }
        $changes = [];
        foreach ($adjustments as $key => $value) {
            if ($key === GameMode::MINES) {
                $changes[] = $value === true ? 'with mines' : 'without mines';
                continue;
            }
            $definition = StandardSettings::schema()->get($key);
            $changes[] = mb_lcfirst($definition->label) . ' ' . self::value($definition, $value);
        }

        return $changes === [] ? $name : $name . ' (' . implode(', ', $changes) . ')';
    }

    private function difference(ColumnDifference $difference): string {
        $definition = $this->columns[$difference->column] ?? null;
        $label = $definition === null ? $difference->column : $definition->label;
        $console = self::value($definition, self::logical($definition, $difference->console));
        $release = match (true) {
            $difference->release === null => 'leaves it as it is',
            $difference->release === '-1' && str_starts_with($difference->column, 'MineType') => 'writes a pod preset whose number is not entered',
            default => 'writes ' . self::value($definition, self::logical($definition, $difference->release)),
        };

        return $label . ': the console has ' . $console . ', LAC ' . $release;
    }

    /** A column's number as staff know it (the console stores "hits to switch" one less) */
    private static function logical(?SettingDefinition $definition, ?string $value): bool|int|string|null {
        if ($definition === null || $definition->type !== SettingType::Int || ! is_numeric($value)) {
            return $value;
        }

        return $definition->mapping(System::Evo6)?->fromColumn((int) $value) ?? $value;
    }

    /** A column's value in words */
    private static function value(?SettingDefinition $definition, bool|int|string|null $value): string {
        if ($value === null || $value === '') {
            return 'nothing';
        }
        if ($definition === null) {
            return (string) $value;
        }
        if ($definition->type === SettingType::Bool) {
            return in_array($value, [true, '1', 1], true) ? 'on' : 'off';
        }
        if ($definition->type === SettingType::Choice) {
            return mb_lcfirst($definition->choices[$value] ?? (string) $value);
        }

        return (string) $value;
    }
}
