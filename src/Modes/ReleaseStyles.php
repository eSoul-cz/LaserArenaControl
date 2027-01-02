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
use Lsr\LgDomain\Mode\Pod\ResolvedPod;
use Lsr\LgDomain\Mode\ResolvedMode;
use Lsr\LgDomain\Mode\Setting\StandardSettings;
use Nette\Utils\Strings;

/**
 * The styles the modes give an EVO-6 console: a plain style per named mode and a working style per base mode, with the
 * pods of the arena.
 */
final readonly class ReleaseStyles
{
    /** The catalogue's pod type of a capture base */
    public const int CAPTURE_POD = 8;

    /** Every catalogue pod type: off, mine, base, capture base */
    private const array POD_TYPES = [0, PodUse::MINE, 4, self::CAPTURE_POD];

    /** What a pod preset without the arena's number resolves to */
    private const int NO_NUMBER = -1;

    private const string WORKING_PREFIX = 'LAC-';

    public static function workingTitle(string $code): string {
        return self::WORKING_PREFIX . mb_strtoupper($code);
    }

    public static function isWorkingTitle(string $title): bool {
        return stripos($title, self::WORKING_PREFIX) === 0;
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
     * } `skipped`: styles the arena cannot hold (a pod role it does not have, a pod preset it has not numbered), with the
     *   reason, by `code` or `code/preset`
     */
    public static function of(iterable $modes, PodLayout $layout): array {
        $resolver = new ModeResolver(StandardSettings::schema());
        $styles = [];
        $skipped = [];
        $numbered = self::numbered($layout);
        foreach ($modes as $mode) {
            if ( ! $mode->supports(System::Evo6)) {
                continue;
            }
            foreach ([null, ...array_keys($mode->presets)] as $preset) {
                $key = $preset === null ? $mode->code : $mode->code . '/' . $preset;
                try {
                    $game = $resolver->resolve($mode, System::Evo6, $preset, layout: $numbered);
                } catch (InvalidModeSettings $e) {
                    $skipped[$key] = $e->getMessage();
                    continue;
                }
                if (self::lacksPodNumber($game)) {
                    $skipped[$key] = 'The arena has not said the number of one of its pod presets.';
                    continue;
                }
                $settings = $game->styleSettings();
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

    /**
     * The pods with an impossible number for every preset the arena has not said its number of. The resolver would
     * otherwise write the catalogue's own number, which at another arena is another preset; {@see self::lacksPodNumber()}
     * tells a game resolved with these pods that needs one.
     */
    public static function numbered(PodLayout $layout): PodLayout {
        return new PodLayout(array_map(
            static fn (PodSlot $slot): PodSlot => new PodSlot(
                $slot->index,
                $slot->name,
                $slot->location,
                $slot->installed,
                $slot->role,
                $slot->types + array_fill_keys(self::POD_TYPES, self::NO_NUMBER),
            ),
            $layout->slots,
        ));
    }

    public static function lacksPodNumber(ResolvedMode $game): bool {
        return array_any($game->pods, static fn (ResolvedPod $pod): bool => $pod->type === self::NO_NUMBER);
    }

    /** A description as the console shows it: one line, without diacritics */
    private static function consoleText(string $text): string {
        return Strings::trim(Strings::replace(Strings::toAscii($text), '~\s+~', ' '));
    }
}
