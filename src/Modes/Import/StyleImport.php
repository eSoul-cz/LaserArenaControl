<?php

declare(strict_types=1);

namespace App\Modes\Import;

use App\Modes\ConsoleExport;
use App\Modes\ReleaseStyles;
use InvalidArgumentException;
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
 * Says for every style of a console which mode, named mode and changes for one game play it, column by column. Nothing is
 * guessed: a style is recognised only when a mode plays it as it is, and one of several modes that do so equally is not
 * chosen. Everything else is "not recognised", with the reason, for a person to decide.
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

    /** The differences an import found, on top of what the arena's fork already changes */
    public static function added(?ModeFork $fork, ModeFork $differences): ModeFork {
        if ($fork === null) {
            return $differences;
        }

        return new ModeFork(
            $fork->modeCode,
            $fork->name,
            $fork->description,
            $fork->public,
            array_replace($fork->settings, $differences->settings),
            $fork->removedSettings,
            $fork->presets,
            $fork->pods,
            $fork->rules,
            array_replace_recursive($fork->advanced, $differences->advanced),
            $fork->approvedFingerprint,
        );
    }

    /**
     * @param array<string, GameMode> $modes   The arena's modes, by code
     * @param PodLayout               $layout  The arena's pods
     * @param array<string, string>   $sources For a base mode the title of the style a person says is the arena's version
     *                                         of it; only from these come differences of the arena
     *
     * @throws InvalidArgumentException When a source cannot be the arena's version of its mode
     * @throws InvalidModeSettings      When the arena lacks a pod the mode of a source needs
     */
    public function report(ConsoleExport $export, array $modes, PodLayout $layout, array $sources = []): ImportReport {
        $styles = [];
        $played = [];
        foreach ($export->styles as $title => $columns) {
            $title = (string) $title;
            if (ConsoleExport::isTournamentStyle($title)) {
                $styles[] = new ImportedStyle($title, ImportStatus::Tournament);
                continue;
            }
            $style = $this->match($title, $columns, $modes, $layout);
            $styles[] = $style;
            if ($style->status === ImportStatus::Same) {
                $played[$style->code . '/' . $style->preset] = true;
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
        $forkSources = [];
        $notKept = [];
        foreach ($sources as $code => $title) {
            $fork = $this->fork($export, $modes[$code] ?? throw new InvalidArgumentException('There is no mode ' . $code . '.'), $title, $layout);
            if ($fork['fork'] !== null) {
                $forks[$code] = $fork['fork'];
                $forkSources[$code] = $fork['source'];
            }
            if ($fork['notKept'] !== []) {
                $notKept[$code] = $fork['notKept'];
            }
        }

        return new ImportReport($styles, $notOnConsole, $forks, $forkSources, $notKept);
    }

    /**
     * @param array<string, bool|int|string|null> $columns
     * @param array<string, GameMode>             $modes
     */
    private function match(string $title, array $columns, array $modes, PodLayout $layout): ImportedStyle {
        $reading = $this->reader->read(System::Evo6, $columns, $layout);
        $solo = self::text($columns['TeamOrSolo'] ?? null);
        if ( ! isset($reading->values['gameStyle']) || ($solo !== '0' && $solo !== '1')) {
            return new ImportedStyle($title, ImportStatus::None, reason: 'The style does not say what kind of game it is (FormatNumber, TeamOrSolo).');
        }
        $mines = self::minesOn($reading->pods);
        $name = self::letters($title);
        /** @var list<ImportedStyle> $exact Every mode and named mode that plays the style as it is */
        $exact = [];
        $nearest = null;
        $nearestScore = null;
        foreach ($modes as $mode) {
            if ( ! $mode->supports(System::Evo6) || $mode->type->isSolo() !== ($solo === '1')) {
                continue;
            }
            foreach ([null, ...array_keys($mode->presets)] as $preset) {
                try {
                    $plain = $this->resolver->resolve($mode, System::Evo6, $preset, layout: ReleaseStyles::numbered($layout));
                    if ( ! self::sameKind($plain, $reading)) {
                        continue 2;
                    }
                    $adjustments = $this->adjustments($mode, $plain, $reading, $mines);
                    $game = $adjustments === [] ? $plain : $this->resolver->resolve($mode, System::Evo6, $preset, $adjustments, ReleaseStyles::numbered($layout));
                } catch (InvalidModeSettings) {
                    continue; // A named mode whose pods the arena does not have
                }
                $differences = self::compare($columns, $game->styleSettings(), $layout);
                $style = new ImportedStyle($title, $adjustments === [] ? ImportStatus::Same : ImportStatus::Variation, $mode->code, $preset, $adjustments, $differences);
                if ($style->realDifferences() === 0) {
                    $exact[] = $style;
                    continue;
                }
                // Only to show the person where to look: the mode the title names first, then the fewest differences
                $score = [self::namesMode($name, $mode) ? 0 : 1, $style->realDifferences() + count($adjustments), $preset === null ? 0 : 1];
                if ($nearestScore === null || $score < $nearestScore) {
                    $nearestScore = $score;
                    $nearest = $style;
                }
            }
        }
        if ($exact !== []) {
            $fewest = min(array_map(static fn (ImportedStyle $style): int => count($style->adjustments), $exact));
            $best = array_values(array_filter($exact, static fn (ImportedStyle $style): bool => count($style->adjustments) === $fewest));
            $codes = array_values(array_unique(array_map(static fn (ImportedStyle $style): string => (string) $style->code, $best)));
            if (count($codes) > 1) {
                return new ImportedStyle($title, ImportStatus::None, reason: 'Several modes play it equally: ' . implode(', ', $codes) . '.');
            }

            // Of one mode and its named modes: the mode before a named one
            return array_find($best, static fn (ImportedStyle $style): bool => $style->preset === null) ?? $best[0];
        }
        if ($nearest === null) {
            return new ImportedStyle($title, ImportStatus::None, reason: 'No mode of the release is this kind of game.');
        }

        return new ImportedStyle(
            $title,
            ImportStatus::None,
            adjustments: $nearest->adjustments,
            differences: $nearest->differences,
            reason: 'No mode plays it as it is.',
            nearestCode: $nearest->code,
            nearestPreset: $nearest->preset,
        );
    }

    /**
     * The arena's own differences of a base mode as the chosen style has them (`fork`, null when none can be kept), and the
     * columns that differ but cannot be kept.
     *
     * @return array{fork: ?ModeFork, source: string, notKept: list<string>}
     */
    private function fork(ConsoleExport $export, GameMode $mode, string $chosen, PodLayout $layout): array {
        $title = array_find(array_keys($export->styles), static fn (int|string $title): bool => mb_strtolower((string) $title) === mb_strtolower($chosen));
        if ($title === null) {
            throw new InvalidArgumentException('The console has no style ' . $chosen . '.');
        }
        $columns = $export->styles[$title];
        $title = (string) $title;
        $reading = $this->reader->read(System::Evo6, $columns, $layout);
        $game = $this->resolver->resolve($mode, System::Evo6, layout: ReleaseStyles::numbered($layout));
        if (
            ConsoleExport::isTournamentStyle($title) || ! isset($reading->values['gameStyle']) || ! self::sameKind($game, $reading)
            || self::text($columns['TeamOrSolo'] ?? null) !== ($mode->type->isSolo() ? '1' : '0')
        ) {
            throw new InvalidArgumentException('The style ' . $title . ' is not the kind of game ' . $mode->code . ' is.');
        }
        $keys = [];
        foreach ($this->schema->forSystem(System::Evo6) as $definition) {
            $keys[$definition->mapping(System::Evo6)->column ?? ''] = $definition->key;
        }
        $settings = [];
        $advanced = [];
        $notKept = [];
        foreach (self::compare($columns, $game->styleSettings(), $layout) as $difference) {
            if ($difference->harmless) {
                continue;
            }
            $column = $difference->column;
            if (isset($keys[$column], $reading->values[$keys[$column]])) {
                $settings[$keys[$column]] = new SettingOverride($reading->values[$keys[$column]]);
            } elseif (isset($reading->advanced[$column])) {
                $advanced[$column] = $reading->advanced[$column];
            } elseif ( ! str_starts_with($column, 'Mine')) {
                // A value the setting refuses, or one the reading does not hold whole: a person is told, not left guessing
                $notKept[] = $column;
            }
        }

        return [
            'fork'    => $settings === [] && $advanced === [] ? null
                : new ModeFork($mode->code, settings: $settings, advanced: $advanced === [] ? [] : [System::Evo6->value => $advanced]),
            'source'  => $title,
            'notKept' => $notKept,
        ];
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
    private static function compare(array $console, array $release, PodLayout $layout): array {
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
            if (preg_match('~^Mine(On|Type|Team|Name)0([0-7])$~D', $column, $pod) === 1) {
                $off = $layout->slots[(int) $pod[2]]->types[0] ?? null;
                $harmless = $pod[1] === 'Name' || (self::podOff($console, $pod[2], $off) && self::podOff($release, $pod[2], $off));
            }
            $differences[] = new ColumnDifference($column, $has === '' ? null : $has, $writes, $harmless);
        }

        return $differences;
    }

    /**
     * Whether a pod does nothing: not switched on, or set to the arena's preset of an off pod.
     *
     * @param array<string, bool|int|string|null> $columns
     */
    private static function podOff(array $columns, string $slot, ?int $offNumber): bool {
        if (self::text($columns['MineOn0' . $slot] ?? null) !== '1') {
            return true;
        }

        return $offNumber !== null && self::text($columns['MineType0' . $slot] ?? null) === (string) $offNumber;
    }

    private static function text(bool|int|string|null $value): string {
        return is_bool($value) ? ($value ? '1' : '0') : trim((string) $value);
    }
}
