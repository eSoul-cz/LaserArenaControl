<?php

declare(strict_types=1);

namespace App\Modes\Import;

use App\Modes\ConsoleExport;
use Lsr\LgDomain\Exception\InvalidModeSettings;
use Lsr\LgDomain\Game\System;
use Lsr\LgDomain\Mode\Fork\ModeFork;
use Lsr\LgDomain\Mode\Fork\SettingOverride;
use Lsr\LgDomain\Mode\GameMode;
use Lsr\LgDomain\Mode\ModeResolver;
use Lsr\LgDomain\Mode\Pod\PodLayout;
use Lsr\LgDomain\Mode\Pod\PodRole;
use Lsr\LgDomain\Mode\Pod\ResolvedPod;
use Lsr\LgDomain\Mode\ResolvedMode;
use Lsr\LgDomain\Mode\Setting\SettingMark;
use Lsr\LgDomain\Mode\Setting\SettingsSchema;
use Lsr\LgDomain\Mode\Setting\StandardSettings;
use Lsr\LgDomain\Mode\StyleReader;
use Lsr\LgDomain\Mode\StyleReading;
use Nette\Utils\Strings;

/**
 * Finds for every style of a console which mode, named mode and changes for one game play it, column by column.
 */
final readonly class StyleImport
{
    /** Never compared: the mode owns the title and text, the console the high score */
    private const array IGNORED = ['Title', 'Description', 'HighScore', 'HighScoreName'];

    /** Settings that make a kind of game; a mode of another kind never plays a style */
    private const array KIND = ['gameStyle', 'zombieOn', 'switchOn', 'vipOn'];

    private SettingsSchema $schema;
    private ModeResolver $resolver;
    private StyleReader $reader;

    public function __construct() {
        $this->schema = StandardSettings::schema();
        $this->resolver = new ModeResolver($this->schema);
        $this->reader = new StyleReader($this->schema);
    }

    /**
     * @param array<string, GameMode> $modes  The arena's modes, by code
     * @param PodLayout               $layout The arena's pods
     */
    public function report(ConsoleExport $export, array $modes, PodLayout $layout): ImportReport {
        $styles = [];
        /** @var array<string, array{style: ImportedStyle, reading: StyleReading}> $bases The style closest to each base mode */
        $bases = [];
        $played = [];
        foreach ($export->styles as $title => $columns) {
            $title = (string) $title;
            if (ConsoleExport::isTournamentStyle($title)) {
                $styles[] = new ImportedStyle($title, ImportStatus::Tournament);
                continue;
            }
            $reading = $this->reader->read(System::Evo6, $columns, $layout);
            $style = $this->match($title, $columns, $reading, $modes, $layout);
            $styles[] = $style;
            if ($style->code === null || $style->adjustments !== []) {
                continue;
            }
            if ($style->realDifferences() === 0) {
                $played[$style->code . '/' . $style->preset] = true;
            }
            if ($style->preset === null && ( ! isset($bases[$style->code]) || $style->realDifferences() < $bases[$style->code]['style']->realDifferences())) {
                $bases[$style->code] = ['style' => $style, 'reading' => $reading];
            }
        }

        $notOnConsole = [];
        foreach ($modes as $mode) {
            if ( ! $mode->supports(System::Evo6)) {
                continue;
            }
            foreach ([null, ...array_keys($mode->presets)] as $preset) {
                if ( ! isset($played[$mode->code . '/' . $preset])) {
                    $notOnConsole[] = ['code' => $mode->code, 'preset' => $preset];
                }
            }
        }

        $forks = [];
        foreach ($bases as $code => $base) {
            $fork = $this->fork($modes[$code], $base['style'], $base['reading']);
            if ($fork !== null) {
                $forks[$code] = $fork;
            }
        }

        return new ImportReport($styles, $notOnConsole, $forks);
    }

    /**
     * @param array<string, bool|int|string|null> $columns
     * @param array<string, GameMode>             $modes
     */
    private function match(string $title, array $columns, StyleReading $reading, array $modes, PodLayout $layout): ImportedStyle {
        $best = null;
        $bestScore = null;
        $solo = (int) ($columns['TeamOrSolo'] ?? 0) === 1;
        $mines = self::minesOn($reading->pods);
        $name = self::letters($title);
        foreach ($modes as $mode) {
            if ( ! $mode->supports(System::Evo6) || $mode->type->isSolo() !== $solo) {
                continue;
            }
            foreach ([null, ...array_keys($mode->presets)] as $preset) {
                try {
                    $plain = $this->resolver->resolve($mode, System::Evo6, $preset, layout: $layout);
                    if ( ! self::sameKind($plain, $reading)) {
                        continue 2;
                    }
                    $adjustments = $this->adjustments($mode, $plain, $reading, $mines);
                    $game = $adjustments === [] ? $plain : $this->resolver->resolve($mode, System::Evo6, $preset, $adjustments, $layout);
                } catch (InvalidModeSettings) {
                    continue; // A named mode whose pods the arena does not have
                }
                $differences = self::compare($columns, $game->styleSettings());
                $style = new ImportedStyle(
                    $title,
                    ImportStatus::Differs,
                    $mode->code,
                    $preset,
                    $adjustments,
                    $differences,
                );
                // The mode the title names first (a CSGO style somebody changed stays CSGO); then the nearest: differences
                // and changes for one game count alike, then fewer differences, then the mode before its named modes
                $named = self::namesMode($name, $mode) ? 0 : 1;
                $score = [$named, $style->realDifferences() + count($adjustments), $style->realDifferences(), count($differences), $preset === null ? 0 : 1];
                if ($bestScore === null || $score < $bestScore) {
                    $bestScore = $score;
                    $best = $style;
                }
            }
        }
        if ($best === null) {
            return new ImportedStyle($title, ImportStatus::None);
        }
        $status = match (true) {
            $best->realDifferences() > 0 => ImportStatus::Differs,
            $best->adjustments !== []    => ImportStatus::Variation,
            default                      => ImportStatus::Same,
        };

        return new ImportedStyle($title, $status, $best->code, $best->preset, $best->adjustments, $best->differences);
    }

    private static function namesMode(string $title, GameMode $mode): bool {
        return array_any(
            [self::letters($mode->name), self::letters($mode->code), self::letters(explode('-', $mode->code)[0])],
            static fn (string $word): bool => $word !== '' && str_contains($title, $word),
        );
    }

    /** Letters and numbers only, without diacritics and case */
    private static function letters(string $text): string {
        return Strings::replace(mb_strtoupper(Strings::toAscii($text)), '~[^A-Z0-9]+~', '');
    }

    private static function sameKind(ResolvedMode $mode, StyleReading $reading): bool {
        return array_all(self::KIND, static fn (string $key): bool => ! isset($reading->values[$key]) || $reading->values[$key] === ($mode->values[$key] ?? null));
    }

    /**
     * The changes for one game that bring the mode to the style.
     *
     * @return array<string, bool|int|string>
     */
    private function adjustments(GameMode $mode, ResolvedMode $plain, StyleReading $reading, bool $mines): array {
        $adjustments = [];
        foreach ($mode->settings as $key => $setting) {
            if ($setting->mark !== SettingMark::Adjustable || ! array_key_exists($key, $reading->values)) {
                continue;
            }
            // With the hit streak off its length says nothing
            if ($key === 'hitstreakLength' && ($reading->values['hitstreakOn'] ?? null) === false) {
                continue;
            }
            $value = $reading->values[$key];
            if ($value !== ($plain->values[$key] ?? null) && $this->schema->get($key)->problem($value, $setting->min, $setting->max) === null) {
                $adjustments[$key] = $value;
            }
        }
        if ($mode->podSwitch && $mines !== self::minesOn($plain->pods)) {
            $adjustments[GameMode::MINES] = $mines;
        }

        return $adjustments;
    }

    /**
     * @param list<ResolvedPod> $pods In the catalogue's numbers or the arena's, off pods not "on"
     */
    private static function minesOn(array $pods): bool {
        return array_any($pods, static fn ($pod): bool => $pod->on && ($pod->role === PodRole::Mine || $pod->role?->isBase() === true));
    }

    /**
     * @param array<string, bool|int|string|null> $console
     * @param array<string, string>               $release
     *
     * @return list<ColumnDifference>
     */
    private static function compare(array $console, array $release): array {
        $differences = [];
        foreach (array_keys($console + $release) as $column) {
            $column = (string) $column;
            if (in_array($column, self::IGNORED, true)) {
                continue;
            }
            $has = self::text($console[$column] ?? null);
            $writes = isset($release[$column]) ? self::text($release[$column]) : null;
            if ($has === ($writes ?? '')) {
                continue;
            }
            // Values of what is switched off in both do nothing
            $harmless = ($column === 'HitstreakLength' || $column === 'HitstreakReward')
                        && self::text($console['HitStreakOn'] ?? null) !== '1' && ($release['HitStreakOn'] ?? '0') !== '1';
            if (preg_match('~^Mine(On|Type|Team|Name)(0[0-7])$~D', $column, $pod) === 1) {
                $off = self::text($console['MineOn' . $pod[2]] ?? null) !== '1' && ($release['MineOn' . $pod[2]] ?? '0') !== '1';
                $harmless = $off || $pod[1] === 'Name';
            }
            $differences[] = new ColumnDifference($column, $has === '' ? null : $has, $writes, $harmless);
        }

        return $differences;
    }

    private static function text(bool|int|string|null $value): string {
        return is_bool($value) ? ($value ? '1' : '0') : trim((string) $value);
    }

    /** The arena's own differences of a base mode; null when the style plays it as the release does */
    private function fork(GameMode $mode, ImportedStyle $style, StyleReading $reading): ?ModeFork {
        $keys = [];
        foreach ($this->schema->forSystem(System::Evo6) as $definition) {
            $keys[$definition->mapping(System::Evo6)->column ?? ''] = $definition->key;
        }
        $settings = [];
        $advanced = [];
        foreach ($style->differences as $difference) {
            $column = $difference->column;
            if (isset($keys[$column], $reading->values[$keys[$column]])) {
                $settings[$keys[$column]] = new SettingOverride($reading->values[$keys[$column]]);
            } elseif (isset($reading->advanced[$column])) {
                $advanced[$column] = $reading->advanced[$column];
            }
        }
        if ($settings === [] && $advanced === []) {
            return null;
        }

        return new ModeFork($mode->code, settings: $settings, advanced: $advanced === [] ? [] : [System::Evo6->value => $advanced]);
    }
}
