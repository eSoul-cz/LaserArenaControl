<?php

declare(strict_types=1);

namespace App\Tools\GameLoading\Setup;

use App\Models\System;
use App\Models\SystemType;
use App\Modes\ArenaModes;
use App\Modes\CentralDefinitions;
use App\Modes\ReleaseStyles;
use App\Modes\SystemModes;
use App\Tools\Console\Setup\FallbackBuilder;
use InvalidArgumentException;
use Lsr\LgDomain\Exception\InvalidModeSettings;
use Lsr\LgDomain\Game\System as GameSystem;
use Lsr\LgDomain\Mode\GameMode;
use Lsr\LgDomain\Mode\ModeResolver;
use Lsr\LgDomain\Mode\Pod\PodLayout;
use Lsr\LgDomain\Mode\Pod\PodRole;
use Lsr\LgDomain\Mode\Pod\PodUse;
use Lsr\LgDomain\Mode\ResolvedMode;
use Lsr\LgDomain\Mode\Setting\SettingType;
use Lsr\LgDomain\Mode\Setting\StandardSettings;
use stdClass;

/**
 * Turns the mode, the named mode and the variations of a load into the style the console loads and, on a console LAC
 * sets up, its whole settings (docs/automatic-modes.md, "The load").
 */
final readonly class LoadSetup
{
    /** The catalogue's pod type of a capture base (docs/automatic-modes.md) */
    private const int CAPTURE_POD = 8;

    private ModeResolver $resolver;

    public function __construct(
        private SystemModes        $systems,
        private ArenaModes         $modes,
        private CentralDefinitions $definitions,
        private FallbackBuilder    $fallbacks,
    ) {
        $this->resolver = new ModeResolver(StandardSettings::schema());
    }

    /**
     * @param array<string, mixed> $data The body of a load
     *
     * @return ConsoleSetup|null Null: load it the way of today (a console with the arena's own styles, a style somebody
     *                           made by hand, a mode the release does not know)
     * @throws InvalidArgumentException The named mode or a variation is not one of the mode, or the console does not
     *                                  hold its style
     * @throws SetupRefused
     */
    public function forLoad(System $system, array $data): ?ConsoleSetup {
        // The tournament module names the style itself
        if ($system->type !== SystemType::EVO6 || ! empty($data['mode']) || ! $this->systems->releaseStyles($system)) {
            return null;
        }
        $modeId = is_numeric($data['game-mode'] ?? null) ? (int) $data['game-mode'] : 0;
        $row = $this->modes->forRow($modeId);
        if ($row === null || in_array($row['mode']->code, $this->definitions->notReady, true)) {
            return null;
        }
        // The old variations were other styles: a console set up by LAC does not hold them
        foreach ((array) ($data['variation'] ?? []) as $suffix) {
            if ($suffix !== '') {
                throw new InvalidArgumentException('This console has no variation styles.');
            }
        }
        $mode = $row['mode'];
        $preset = array_key_exists('preset', $data) ? $data['preset'] : $row['preset'];
        $preset = is_string($preset) && $preset !== '' ? $preset : null;
        if ($preset !== null && ! isset($mode->presets[$preset])) {
            throw new InvalidArgumentException('The mode ' . $mode->code . ' has no named mode ' . $preset . '.');
        }
        $why = $this->systems->automaticUnavailable($system);
        $layout = $this->modes->layout();
        // A console holds no style of a Capture mode while the arena has no number for its capture pods, and the
        // catalogue's number must never be written into it instead
        if (array_any($mode->pods, static fn (PodUse $use): bool => $use->type === self::CAPTURE_POD)
            && ReleaseStyles::of([$mode], $layout)['styles'] === []) {
            throw $this->notOnConsole($mode);
        }
        try {
            // Accepting the offered plain style: no variations, and the named mode the offer named
            if (filter_var($data['plain'] ?? false, FILTER_VALIDATE_BOOL)) {
                $title = $this->modes->plainStyle($system, $mode, $preset);
                if ($title === null) {
                    $preset = null;
                    $title = $this->modes->plainStyle($system, $mode, null) ?? throw $this->notOnConsole($mode);
                }
                return $this->setup($modeId, $mode, $preset, [], $this->resolve($mode, $preset, [], $layout), $title, null, $why);
            }
            $adjust = $this->adjustments($data['adjust'] ?? []);
            $unchanged = $this->resolve($mode, $preset, [], $layout);
            $wanted = $adjust === [] ? $unchanged : $this->resolve($mode, $preset, $adjust, $layout);
            $changed = $this->changed($unchanged, $adjust);
            if ($why === null) {
                return $this->setup($modeId, $mode, $preset, $changed, $wanted, $this->modes->workingStyle($mode), $wanted->styleSettings(), $why);
            }
            $title = $this->modes->plainStyle($system, $mode, $preset);
            if ($changed === [] && $title !== null) {
                return $this->setup($modeId, $mode, $preset, [], $unchanged, $title, null, $why);
            }
        } catch (InvalidModeSettings $e) {
            throw new InvalidArgumentException($e->getMessage(), previous: $e);
        }
        // The variations or the named mode would be dropped: never by itself
        $message = $changed === []
            ? lang('Tento pojmenovaný mód v konzoli ještě není, hra se nenačetla.', domain: 'gameLoad')
            : lang('Úpravy hry teď do konzole zapsat nejde, hra se nenačetla.', domain: 'gameLoad');
        $fallback = $this->fallbacks->build($system, ['code' => $mode->code, 'preset' => $preset, 'adjust' => $changed], 'notWritten', $message);
        if ($fallback['title'] === null) {
            throw $this->notOnConsole($mode);
        }
        throw new SetupRefused($message, $fallback);
    }

    private function notOnConsole(GameMode $mode): InvalidArgumentException {
        return new InvalidArgumentException('The console holds no style of the mode ' . $mode->code . '. Set the console up in the settings.');
    }

    /**
     * @param array<string, bool|int|string> $adjust
     */
    private function resolve(GameMode $mode, ?string $preset, array $adjust, PodLayout $layout): ResolvedMode {
        return $this->resolver->resolve($mode, GameSystem::Evo6, $preset, $adjust, $layout);
    }

    /**
     * @param array<string, bool|int|string> $changed
     * @param array<string, string>|null     $settings
     */
    private function setup(
        int          $rowId,
        GameMode     $mode,
        ?string      $preset,
        array        $changed,
        ResolvedMode $resolved,
        string       $title,
        ?array       $settings,
        ?string      $why,
    ): ConsoleSetup {
        $modeId = $this->modes->rowOf($mode->code, $preset) ?? $rowId;
        $meta = ['v' => 1, 'modeId' => $modeId, 'code' => $mode->code, 'preset' => $preset];
        if ($preset !== null) {
            $meta['presetName'] = $mode->preset($preset)->name;
        }
        $meta += [
            // An object also when empty, in the load file and on LaserLiga
            'adjust'    => $changed === [] ? new stdClass() : $changed,
            'notRanked' => ! $resolved->isRankable(),
            'reasons'   => $resolved->unrankedBy,
        ];

        return new ConsoleSetup($modeId, $title, $settings, $meta, $resolved, $why);
    }

    /**
     * The variations as their settings' types: a form sends numbers and switches as text.
     *
     * @return array<string, bool|int|string>
     * @throws InvalidArgumentException
     */
    private function adjustments(mixed $adjust): array {
        if ( ! is_array($adjust)) {
            throw new InvalidArgumentException('`adjust` is not a list of settings.');
        }
        $schema = StandardSettings::schema();
        $typed = [];
        foreach ($adjust as $key => $value) {
            $key = (string) $key;
            $type = $key === GameMode::MINES ? SettingType::Bool : ($schema->has($key) ? $schema->get($key)->type : null);
            if ( ! is_bool($value) && ! is_int($value) && ! is_string($value)) {
                throw new InvalidArgumentException('The value of ' . $key . ' is not a setting.');
            }
            if ($type === SettingType::Bool && ! is_bool($value)) {
                $value = filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? $value;
            } elseif ($type === SettingType::Int && is_string($value)) {
                $value = filter_var($value, FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE) ?? $value;
            }
            // A wrong value is left as it came: the resolver says what is wrong with it
            $typed[$key] = $value;
        }

        return $typed;
    }

    /**
     * The variations that change something: a form sends every field, changed or not.
     *
     * @param array<string, bool|int|string> $adjust Already accepted by the resolver
     *
     * @return array<string, bool|int|string>
     */
    private function changed(ResolvedMode $unchanged, array $adjust): array {
        $changed = [];
        foreach ($adjust as $key => $value) {
            if ($key === GameMode::MINES) {
                $on = false;
                foreach ($unchanged->pods as $pod) {
                    $on = $on || ($pod->role === PodRole::Mine && $pod->on);
                }
                if ($on !== $value) {
                    $changed[$key] = $value;
                }
                continue;
            }
            $normalised = StandardSettings::schema()->get($key)->normalise($value);
            if (($unchanged->values[$key] ?? null) !== $normalised) {
                $changed[$key] = $normalised;
            }
        }

        return $changed;
    }
}
