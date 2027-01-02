<?php

declare(strict_types=1);

namespace App\Modes;

use Lsr\LgDomain\Exception\InvalidModeSettings;
use Lsr\LgDomain\Game\System;
use Lsr\LgDomain\Mode\GameMode;
use Lsr\LgDomain\Mode\ModeResolver;
use Lsr\LgDomain\Mode\Pod\PodLayout;
use Lsr\LgDomain\Mode\Pod\PodSlot;
use Lsr\LgDomain\Mode\Pod\PodUse;
use Lsr\LgDomain\Mode\Setting\StandardSettings;
use Nette\Utils\Strings;

/**
 * The styles the modes give an EVO-6 console: a plain style per named mode and a working style per base mode, with the
 * pods of the arena.
 */
final readonly class ReleaseStyles
{
    /**
     * The catalogue's pod type of a capture base. Arenas number its console preset differently, and another arena's
     * number is a preset that does nothing, so it is never assumed: the slot's `types` has to say it.
     */
    public const int CAPTURE_POD = 8;

    private const string WORKING_PREFIX = 'LAC-';

    public static function workingTitle(string $code): string {
        return self::WORKING_PREFIX . mb_strtoupper($code);
    }

    public static function plainTitle(GameMode $mode, ?string $preset): string {
        return $preset === null ? $mode->title ?? $mode->code : $mode->preset($preset)->title ?? $mode->code . '-' . $preset;
    }

    /**
     * How many styles the modes give, whatever the arena's pods.
     *
     * @param iterable<GameMode> $modes
     */
    public static function count(iterable $modes): int {
        $count = 0;
        foreach ($modes as $mode) {
            if ($mode->supports(System::Evo6)) {
                $count += count($mode->presets) + 2;
            }
        }

        return $count;
    }

    /**
     * @param iterable<GameMode> $modes
     *
     * @return array{
     *     styles: list<array{title: string, code: string, preset: ?string, settings: array<string, string>}>,
     *     skipped: array<string, string>
     * } `skipped`: styles the arena cannot hold (a pod role it does not have), with the reason, by `code` or `code/preset`
     */
    public static function of(iterable $modes, PodLayout $layout): array {
        $resolver = new ModeResolver(StandardSettings::schema());
        $styles = [];
        $skipped = [];
        foreach ($modes as $mode) {
            if ( ! $mode->supports(System::Evo6)) {
                continue;
            }
            if (self::lacksCapturePreset($mode, $layout)) {
                $skipped[$mode->code] = 'The number of the arena\'s Capture pod preset is not set.';
                continue;
            }
            foreach ([null, ...array_keys($mode->presets)] as $preset) {
                try {
                    $settings = $resolver->resolve($mode, System::Evo6, $preset, layout: $layout)->styleSettings();
                } catch (InvalidModeSettings $e) {
                    $skipped[$preset === null ? $mode->code : $mode->code . '/' . $preset] = $e->getMessage();
                    continue;
                }
                $named = $preset === null ? null : $mode->presets[$preset];
                $settings['Description'] = self::consoleText(($named->description ?? '') ?: $mode->description ?: $mode->name);
                $styles[] = ['title' => self::plainTitle($mode, $preset), 'code' => $mode->code, 'preset' => $preset, 'settings' => $settings];
                if ($preset === null) {
                    $styles[] = ['title' => self::workingTitle($mode->code), 'code' => $mode->code, 'preset' => null, 'settings' => $settings];
                }
            }
        }

        return ['styles' => $styles, 'skipped' => $skipped];
    }

    private static function lacksCapturePreset(GameMode $mode, PodLayout $layout): bool {
        return array_any(
            $mode->pods,
            static fn (PodUse $use): bool => $use->type === self::CAPTURE_POD && array_any(
                $layout->slots,
                static fn (PodSlot $slot): bool => $slot->role === $use->role && ! isset($slot->types[self::CAPTURE_POD]),
            ),
        );
    }

    /** A description as the console shows it: one line, without diacritics */
    private static function consoleText(string $text): string {
        return Strings::trim(Strings::replace(Strings::toAscii($text), '~\s+~', ' '));
    }
}
