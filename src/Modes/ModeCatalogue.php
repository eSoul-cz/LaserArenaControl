<?php

declare(strict_types=1);

namespace App\Modes;

use App\Game\Infrastructure\DibiModeCatalogue;
use App\Models\System;
use Lsr\Db\Connection;
use Lsr\LgDomain\Db\QueryRows;
use Lsr\LgDomain\Exception\InvalidModeSettings;
use Lsr\LgDomain\Game\System as GameSystem;
use Lsr\LgDomain\Mode\Fork\ModeFork;
use Lsr\LgDomain\Mode\GameMode;
use Lsr\LgDomain\Mode\ModeResolver;
use Lsr\LgDomain\Mode\Pod\PodLayout;
use Lsr\LgDomain\Mode\Pod\PodRole;
use Lsr\LgDomain\Mode\Preset;
use Lsr\LgDomain\Mode\ResolvedMode;
use Lsr\LgDomain\Mode\Setting\StandardSettings;
use Lsr\LgDomain\Mode\SettingDifference;
use Lsr\LgDomain\Mode\StyleReader;
use Lsr\LgDomain\Mode\StyleReading;
use Nette\Utils\Strings;

final class ModeCatalogue implements ArenaModes, ModeEditor
{
    /** What the console refuses in a title ({@see ModeResolver::problems()}) */
    private const string TITLE_REFUSED = '~[^\x20-\x7E]|[{}#,"\[\]]~';
    private const int TITLE_LENGTH = 40;

    private readonly ModeResolver $resolver;

    public function __construct(
        private readonly DibiModeCatalogue $catalogue,
        private readonly ConsoleStyleStore $store,
        private readonly Connection        $db,
    ) {
        $this->resolver = new ModeResolver(StandardSettings::schema());
    }

    public function forRow(int $modeId): ?array {
        $rows = QueryRows::fetch($this->db, 'SELECT [code], [preset] FROM [game_mode_codes] WHERE [id_mode] = %i', $modeId);
        if ( ! isset($rows[0])) {
            return null;
        }
        $mode = $this->catalogue->byCode($rows[0]->string('code'));
        $preset = $rows[0]->stringOrNull('preset');
        if ($mode === null || ($preset !== null && ! isset($mode->presets[$preset]))) {
            return null;
        }

        return ['mode' => $mode, 'preset' => $preset];
    }

    public function rowOf(string $code, ?string $preset): ?int {
        // The row of the named mode first, then the base mode's
        $rows = QueryRows::fetch(
            $this->db,
            'SELECT [id_mode] FROM [game_mode_codes] WHERE [code] = %s AND ([preset] IS NULL OR [preset] = %s) ORDER BY [preset] IS NULL, [id_mode] LIMIT 1',
            $code,
            $preset,
        );

        return isset($rows[0]) ? $rows[0]->int('id_mode') : null;
    }

    public function all(): array {
        $modes = [];
        foreach ($this->catalogue->modes() as $mode) {
            $modes[$mode->code] = $mode;
        }

        return $modes;
    }

    public function layout(): PodLayout {
        return $this->catalogue->layout();
    }

    public function workingStyle(GameMode $mode): string {
        return ReleaseStyles::workingTitle($mode->code);
    }

    public function plainStyle(System $system, GameMode $mode, ?string $preset): ?string {
        $working = mb_strtolower($this->workingStyle($mode));
        foreach ($this->store->written((int) $system->id) as $key => $style) {
            if ($style['code'] === $mode->code && $style['preset'] === $preset && $key !== $working) {
                return $style['title'];
            }
        }

        return null;
    }

    public function ofStyle(System $system, string $title): ?array {
        $style = $this->store->written((int) $system->id)[mb_strtolower($title)] ?? null;
        if ($style === null) {
            return null;
        }
        $modeId = $this->rowOf($style['code'], $style['preset']);

        return $modeId === null ? null : ['modeId' => $modeId, 'code' => $style['code'], 'preset' => $style['preset']];
    }

    public function fallback(System $system, GameMode $mode, ?string $preset, ResolvedMode $wanted): ?Fallback {
        $offered = $preset;
        $title = $this->plainStyle($system, $mode, $offered);
        if ($title === null && $offered !== null) {
            $offered = null;
            $title = $this->plainStyle($system, $mode, null);
        }
        if ($title === null) {
            return null;
        }
        // What the console holds is what was written to it, not what the mode says today
        $plays = new StyleReader(StandardSettings::schema())
            ->read(GameSystem::Evo6, $this->store->written((int) $system->id)[mb_strtolower($title)]['settings'], $this->layout());

        return new Fallback($title, $offered, self::differences($wanted, $plays));
    }

    public function central(string $code): ?GameMode {
        return $this->catalogue->central($code);
    }

    public function fork(string $code): ?ModeFork {
        return $this->catalogue->fork($code);
    }

    public function saveFork(ModeFork $fork): void {
        $central = $this->central($fork->modeCode)
                   ?? throw new InvalidModeSettings('There is no mode ' . $fork->modeCode . ' to change.');
        $modes = $this->all();
        // A title the mode already has stays, whatever happened to that style on a console
        $had = [];
        foreach (isset($modes[$central->code]) ? $modes[$central->code]->presets : [] as $preset) {
            if ($preset->title !== null) {
                $had[mb_strtolower($preset->title)] = true;
            }
        }
        unset($modes[$central->code]);
        // Titles of styles somebody made by hand on a console: a named mode never takes one
        $foreign = $this->store->foreignTitlesAnywhere();
        $fork = self::titled($central, $fork, $modes, $foreign);
        if ($fork->toArray() === new ModeFork($central->code)->toArray()) {
            $this->catalogue->deleteFork($central->code);
            return;
        }
        $effective = $fork->apply($central);
        $problems = $this->resolver->problems($effective);
        $titles = self::titles($modes);
        foreach ([null, ...array_keys($effective->presets)] as $preset) {
            $title = ReleaseStyles::plainTitle($effective, $preset);
            if (isset($titles[strtolower($title)])) {
                $problems[] = 'The console title "' . $title . '" is used by another mode.';
            }
        }
        foreach ($effective->presets as $code => $preset) {
            $title = $preset->title;
            if ($title === null || isset($had[mb_strtolower($title)]) || $title === ($central->presets[$code]->title ?? null)) {
                continue;
            }
            if (ConsoleExport::isTournamentStyle($title)) {
                $problems[] = 'The console title "' . $title . '" reads as a tournament style, which is made by hand; name the mode otherwise.';
            } elseif (isset($foreign[mb_strtolower($title)])) {
                $problems[] = 'The console holds a style "' . $title . '" that LAC did not write.';
            }
        }
        $modes[$effective->code] = $effective;
        if (ReleaseStyles::count($modes) > ConsoleStyleSet::MAX_STYLES - ConsoleStyleSet::FREE_PLACES) {
            $problems[] = 'The console would not hold so many styles.';
        }
        if ($problems !== []) {
            throw new InvalidModeSettings(implode(' ', $problems));
        }
        $this->catalogue->saveFork($fork);
    }

    public function saveLayout(PodLayout $layout): void {
        $this->catalogue->saveLayout($layout);
    }

    /**
     * How a game of `$plays` differs from `$wanted`: settings, mines, then the other pods.
     *
     * @return list<SettingDifference>
     */
    private static function differences(ResolvedMode $wanted, StyleReading $plays): array {
        $differences = [];
        foreach ($wanted->values as $key => $value) {
            if ($key !== 'highScore' && array_key_exists($key, $plays->values) && $plays->values[$key] !== $value) {
                $differences[] = new SettingDifference($key, $value, $plays->values[$key]);
            }
        }
        $offered = array_column($plays->pods, null, 'slot');
        $mines = [false, false];
        foreach ($wanted->pods as $pod) {
            $other = $offered[$pod->slot] ?? null;
            if ($other === null) {
                continue;
            }
            if ($pod->role === PodRole::Mine) {
                $mines = [$mines[0] || $pod->on, $mines[1] || $other->on];
                continue;
            }
            if ($pod->on !== $other->on || ($pod->on && $pod->type !== $other->type)) {
                $differences[] = new SettingDifference('pods.' . $pod->slot . '.type', $pod->on ? $pod->type : 0, $other->on ? $other->type : 0);
            } elseif ($pod->on && $pod->team !== $other->team) {
                $differences[] = new SettingDifference('pods.' . $pod->slot . '.team', $pod->team, $other->team);
            }
        }
        if ($mines[0] !== $mines[1]) {
            $differences[] = new SettingDifference(GameMode::MINES, $mines[0], $mines[1]);
        }

        return $differences;
    }

    /**
     * The fork with a console title for every named mode it adds without one.
     *
     * @param array<string, GameMode> $others
     * @param array<string, string>   $foreign Titles of hand-made styles, by lower-case title
     */
    private static function titled(GameMode $central, ModeFork $fork, array $others, array $foreign): ModeFork {
        $taken = self::titles($others);
        foreach (array_keys($foreign) as $title) {
            $taken[strtolower((string) $title)] = true;
        }
        foreach ([$central, ...array_values($others)] as $mode) {
            $taken[strtolower(ReleaseStyles::workingTitle($mode->code))] = true;
        }
        foreach ([null, ...array_keys($central->presets)] as $preset) {
            $taken[strtolower(ReleaseStyles::plainTitle($central, $preset))] = true;
        }
        foreach ($fork->presets as $preset) {
            if ($preset?->title !== null) {
                $taken[strtolower($preset->title)] = true;
            }
        }
        $presets = $fork->presets;
        foreach ($presets as $code => $preset) {
            if ($preset === null || $preset->title !== null || isset($central->presets[$code])) {
                continue;
            }
            $title = self::freeTitle(($central->title ?? $central->code) . ' ' . $preset->name, $taken);
            $taken[strtolower($title)] = true;
            $presets[$code] = new Preset($preset->code, $preset->name, $preset->settings, $preset->podOverrides, $preset->public, $preset->rankable, $preset->description, $title, $preset->audience, $preset->audienceReason);
        }

        return new ModeFork($fork->modeCode, $fork->name, $fork->description, $fork->public, $fork->settings, $fork->removedSettings, $presets, $fork->pods, $fork->rules, $fork->advanced, $fork->approvedFingerprint);
    }

    /**
     * @param array<string, true> $taken Titles in use, lower case
     */
    private static function freeTitle(string $wanted, array $taken): string {
        $base = Strings::trim(Strings::replace(Strings::replace(mb_strtoupper(Strings::toAscii($wanted)), self::TITLE_REFUSED, ''), '~ +~', ' '));
        $base = str_starts_with($base, 'LAC-') ? substr($base, 4) : $base;
        $title = rtrim(substr($base, 0, self::TITLE_LENGTH));
        for ($n = 2; $title === '' || isset($taken[strtolower($title)]); $n++) {
            $title = ltrim(rtrim(substr($base, 0, self::TITLE_LENGTH - 1 - strlen((string) $n))) . ' ' . $n);
        }

        return $title;
    }

    /**
     * @param array<string, GameMode> $modes
     *
     * @return array<string, true> Titles of the plain styles, lower case
     */
    private static function titles(array $modes): array {
        $titles = [];
        foreach ($modes as $mode) {
            foreach ([null, ...array_keys($mode->presets)] as $preset) {
                $titles[strtolower(ReleaseStyles::plainTitle($mode, $preset))] = true;
            }
        }

        return $titles;
    }
}
