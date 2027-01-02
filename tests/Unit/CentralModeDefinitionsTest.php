<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Modes\CentralDefinitions;
use App\Modes\ReleaseStyles;
use Lsr\LgDomain\Game\System;
use Lsr\LgDomain\Mode\Audience;
use Lsr\LgDomain\Mode\GameMode;
use Lsr\LgDomain\Mode\ModeResolver;
use Lsr\LgDomain\Mode\Pod\PodLayout;
use Lsr\LgDomain\Mode\Pod\PodSlot;
use Lsr\LgDomain\Mode\Setting\ProfileColumns;
use Lsr\LgDomain\Mode\Setting\StandardSettings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\InventedConsole;

/**
 * The definitions shipped with the release (`config/modes/central.json`).
 */
final class CentralModeDefinitionsTest extends TestCase
{
    /** Texts a console leaves empty where no sound, music or light scene is set */
    private const string MAY_BE_EMPTY = '~^(DmxScene|Mp3|Effect(Armed|Play|GameOver|Start|PlayEnd|StartEnd)$)~';

    #[Test]
    public function every_style_holds_every_console_column_and_fits_the_console(): void {
        $layout = InventedConsole::pods();
        $styles = ReleaseStyles::of(InventedConsole::modes(), $layout);

        self::assertSame([], $styles['skipped']);
        self::assertLessThanOrEqual(88, count($styles['styles']));
        // The console owns the high score, the style its title; the mode's type is written as TeamOrSolo
        $all = array_diff(ProfileColumns::forSystem(System::Evo6), ['Title', 'HighScore', 'HighScoreName']);
        foreach ($styles['styles'] as $style) {
            $missing = array_filter(
                array_diff($all, array_keys($style['settings'])),
                static fn (string $column): bool => preg_match(self::MAY_BE_EMPTY, $column) !== 1,
            );
            self::assertSame([], array_values($missing), $style['title']);
            // The narrowest a text column of the console holds
            self::assertLessThanOrEqual(255, strlen($style['settings']['Description']), $style['title']);
        }
        $titles = array_map(static fn (array $style): string => mb_strtolower($style['title']), $styles['styles']);
        self::assertSame($titles, array_values(array_unique($titles)));
    }

    /**
     * @return iterable<string, array{string, ?string, array<string, bool|int>, bool}>
     */
    public static function games(): iterable {
        yield 'team deathmatch, 15 minutes' => ['tdm', null, [], true];
        yield 'with mines and a hit streak' => ['dm', 'mines', ['hitstreakOn' => true, 'hitstreakLength' => 3], true];
        yield 'friendly fire off' => ['tdm', '13min', ['teamHits' => false], true];
        yield 'too short' => ['tdm', null, ['playTime' => 4], false];
        yield 'too long' => ['tdm', null, ['playTime' => 21], false];
        yield 'back in the game too fast' => ['tdm', null, ['hitTime' => 2], false];
        yield '70 shots a minute' => ['tdm', null, ['ammo' => 1050], true];
        yield 'fewer shots' => ['tdm', null, ['ammo' => 1049], false];
        yield 'limited lives' => ['tdm', null, ['lives' => 10], false];
        yield 'the dark' => ['tdm', 'tma', [], true];
        yield 'the dark without reloading' => ['dm', 'tma', ['ammoClips' => 0], true];
        yield 'revolver' => ['tdm', 'revolver', [], false];
        yield '100 shots' => ['dm', 'naboje', [], false];
        yield 'CSGO' => ['csgo', null, [], false];
        yield 'survival' => ['survival-team', null, [], false];
        yield 'gladiator' => ['gladiator', null, [], false];
        yield 'rock, paper, scissors' => ['knp', null, [], false];
    }

    /**
     * @param array<string, bool|int> $adjustments
     */
    #[Test]
    #[DataProvider('games')]
    public function a_game_counts_for_the_ranks_as_the_rules_say(string $code, ?string $preset, array $adjustments, bool $ranked): void {
        $game = new ModeResolver(StandardSettings::schema())
            ->resolve(InventedConsole::modes()[$code], System::Evo6, $preset, $adjustments, InventedConsole::pods());

        self::assertSame($ranked, $game->isRankable(), implode(' ', $game->unrankableReasons));
    }

    #[Test]
    public function modes_for_booked_groups_are_never_offered_in_self_service(): void {
        $groups = array_filter(InventedConsole::modes(), static fn (GameMode $mode): bool => $mode->audience === Audience::Groups);

        self::assertSame(['apokalypsa', 'barvicky', 'capture', 'csgo'], self::sorted(array_keys($groups)));
        foreach ($groups as $mode) {
            self::assertFalse($mode->public, $mode->code);
            self::assertNotSame('', $mode->audienceReason, $mode->code);
        }
    }

    #[Test]
    public function capture_switches_on_its_two_pods_on_the_bases_with_the_arenas_own_preset(): void {
        $columns = new ModeResolver(StandardSettings::schema())
            ->resolve(InventedConsole::modes()['capture'], System::Evo6, layout: InventedConsole::pods())->columns;

        // Upper base in the ocean colour, lower base in pink, both the arena's number of the capture preset
        self::assertSame(
            [[true, 9, 5], [true, 9, 3]],
            array_map(static fn (string $pod): array => [$columns['MineOn0' . $pod], $columns['MineType0' . $pod], $columns['MineTeam0' . $pod]], ['3', '4']),
        );
        self::assertSame(99, $columns['Lives']);
    }

    #[Test]
    public function capture_gets_no_style_until_the_arena_says_its_preset_number(): void {
        $slots = array_map(
            static fn (PodSlot $slot): PodSlot => new PodSlot($slot->index, $slot->name, installed: $slot->installed, role: $slot->role, types: array_diff_key($slot->types, [8 => null])),
            InventedConsole::pods()->slots,
        );

        $styles = ReleaseStyles::of(InventedConsole::modes(), new PodLayout($slots));

        self::assertSame(['capture'], array_keys($styles['skipped']));
        self::assertNotContains('capture', array_column($styles['styles'], 'code'));
    }

    #[Test]
    public function only_captures_extra_guns_are_no_players(): void {
        self::assertSame(['capture' => [3, 5]], CentralDefinitions::fromFile(ROOT . 'config/modes/central.json')->noPlayerColors);
    }

    #[Test]
    public function a_row_named_as_older_arenas_name_it_stands_for_its_mode(): void {
        $codes = CentralDefinitions::fromFile(ROOT . 'config/modes/central.json')->codesOfRows([
            ['id' => 1, 'name' => 'Team Survival', 'type' => 'TEAM'],
            ['id' => 2, 'name' => 'Týmový survival', 'type' => 'TEAM'],
            ['id' => 3, 'name' => 'Zakladny', 'type' => 'TEAM'],
            ['id' => 4, 'name' => '100 naboju', 'type' => 'SOLO'],
            // A name of one mode is that mode, whatever type the old row has
            ['id' => 5, 'name' => 'Barvičky', 'type' => 'SOLO'],
        ]);

        self::assertSame(['survival-team', 'survival-team', 'zakladny', 'dm', 'barvicky'], array_column($codes->codes, 'code'));
        self::assertSame([], $codes->unknown);
    }

    #[Test]
    public function a_mode_that_is_not_ready_is_kept_but_not_offered(): void {
        $data = json_decode((string) file_get_contents(ROOT . 'config/modes/central.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        $data['notReady'] = ['capture'];

        $definitions = CentralDefinitions::fromArray($data);

        self::assertArrayHasKey('capture', $definitions->modes);
        self::assertNotContains('capture', $definitions->readyCodes());
    }

    #[Test]
    public function a_row_of_a_shared_name_is_told_apart_by_its_type_and_never_guessed(): void {
        $codes = CentralDefinitions::fromFile(ROOT . 'config/modes/central.json')->codesOfRows([
            ['id' => 1, 'name' => 'Team Deathmatch', 'type' => 'TEAM'],
            ['id' => 7, 'name' => 'T.M.A - solo', 'type' => 'SOLO'],
            ['id' => 9, 'name' => 'Survival', 'type' => 'SOLO'],
            ['id' => 10, 'name' => 'survival', 'type' => 'TEAM'],
            ['id' => 11, 'name' => 'Revolver', 'type' => 'TEAM'],
            ['id' => 12, 'name' => 'Naše hra', 'type' => 'TEAM'],
            ['id' => 13, 'name' => 'Survival', 'type' => 'OTHER'],
        ]);

        self::assertSame(
            [
                1  => ['code' => 'tdm', 'preset' => null],
                7  => ['code' => 'dm', 'preset' => 'tma'],
                9  => ['code' => 'survival-solo', 'preset' => null],
                10 => ['code' => 'survival-team', 'preset' => null],
                11 => ['code' => 'tdm', 'preset' => 'revolver'],
            ],
            $codes->codes,
        );
        self::assertSame([12 => 'Naše hra'], $codes->unknown);
        self::assertSame([13 => 'Survival'], $codes->ambiguous);
    }

    /**
     * @param list<string> $values
     *
     * @return list<string>
     */
    private static function sorted(array $values): array {
        sort($values);

        return $values;
    }
}
