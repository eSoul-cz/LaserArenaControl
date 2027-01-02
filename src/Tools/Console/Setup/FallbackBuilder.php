<?php

declare(strict_types=1);

namespace App\Tools\Console\Setup;

use App\Models\System;
use App\Modes\ArenaModes;
use App\Modes\ReleaseStyles;
use App\Modes\SettingLabels;
use Lsr\LgDomain\Exception\InvalidModeSettings;
use Lsr\LgDomain\Game\System as GameSystem;
use Lsr\LgDomain\Mode\ModeResolver;
use Lsr\LgDomain\Mode\Setting\StandardSettings;
use Lsr\LgDomain\Mode\SettingDifference;

/**
 * The plain style offered instead of a game that could not be written into the console, with what differs from what
 * the staff wanted. Accepting it is the same load with `plain: true`.
 */
final readonly class FallbackBuilder
{
    public function __construct(private ArenaModes $modes) {
    }

    /**
     * @param array<string, mixed> $setup    `meta.setup` of the game that was wanted
     * @param string               $settings What became of the style: `written`, `notWritten`, `unconfirmed`
     *
     * @return array{settings: string, message: string, title: ?string, preset: ?string, differences: list<array{key: string, label: string, wanted: string, got: string}>}
     */
    public function build(System $system, array $setup, string $settings, string $message): array {
        $offer = ['settings' => $settings, 'message' => $message, 'title' => null, 'preset' => null, 'differences' => []];
        $code = $setup['code'] ?? null;
        $preset = $setup['preset'] ?? null;
        $mode = is_string($code) ? $this->modes->all()[$code] ?? null : null;
        if ($mode === null) {
            return $offer;
        }
        /** @var array<string, bool|int|string> $adjust */
        $adjust = (array) ($setup['adjust'] ?? []);
        try {
            $preset = is_string($preset) ? $preset : null;
            $wanted = new ModeResolver(StandardSettings::schema())
                ->resolve($mode, GameSystem::Evo6, $preset, $adjust, ReleaseStyles::numbered($this->modes->layout()));
            $fallback = $this->modes->fallback($system, $mode, $preset, $wanted);
        } catch (InvalidModeSettings) {
            // The modes changed since the load: nothing to compare with, only a retry is left
            return $offer;
        }
        if ($fallback === null) {
            return $offer;
        }
        $offer['title'] = $fallback->title;
        $offer['preset'] = $fallback->preset;
        $offer['differences'] = array_map(
            static fn (SettingDifference $difference): array => [
                'key'    => $difference->key,
                'label'  => SettingLabels::label($difference->key),
                'wanted' => SettingLabels::value($difference->key, $difference->expected),
                'got'    => SettingLabels::value($difference->key, $difference->observed),
            ],
            $fallback->differences,
        );

        return $offer;
    }
}
