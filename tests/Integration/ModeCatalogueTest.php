<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Cli\Commands\Modes\ImportStylesCommand;
use App\Models\System;
use App\Modes\ArenaModes;
use App\Modes\ConsoleStyles;
use App\Modes\ConsoleStyleStore;
use App\Modes\ModeEditor;
use Lsr\Core\App;
use Lsr\LgDomain\Exception\InvalidModeSettings;
use Lsr\LgDomain\Game\System as GameSystem;
use Lsr\LgDomain\Mode\Audience;
use Lsr\LgDomain\Mode\Fork\ModeFork;
use Lsr\LgDomain\Mode\ModeResolver;
use Lsr\LgDomain\Mode\Pod\PodSlot;
use Lsr\LgDomain\Mode\Preset;
use Lsr\LgDomain\Mode\Setting\StandardSettings;
use Lsr\LgDomain\Mode\SettingDifference;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Tester\CommandTester;
use Tests\Support\InventedConsole;
use Tests\Support\UnifiedGamesSandbox;

/**
 * The arena's modes and the styles of a console set up by LAC. Needs the database installed (`bin/console install`); run
 * with `composer test:integration`. Every test runs in a rolled-back transaction.
 */
final class ModeCatalogueTest extends TestCase
{
    use UnifiedGamesSandbox;

    private string $file = '';

    protected function tearDown(): void {
        if ($this->file !== '') {
            unlink($this->file);
        }
    }

    #[Test]
    public function the_install_ties_the_rows_of_the_game_modes_to_the_releases_modes(): void {
        $modes = $this->service(ArenaModes::class);

        self::assertSame(
            [['tdm', null], ['dm', 'tma'], ['survival-solo', null], ['survival-team', null]],
            array_map(
                static function (int $row) use ($modes): array {
                    $mode = $modes->forRow($row);
                    return [$mode['mode']->code ?? null, $mode['preset'] ?? null];
                },
                [1, 7, 9, 10],
            ),
        );
        // Capture has its own two pods and is for booked groups only
        self::assertSame(Audience::Groups, $modes->all()['capture']->audience);
        // A named mode without a row of its own is stored under its base's
        self::assertSame([7, 1, 3, null], [$modes->rowOf('dm', 'tma'), $modes->rowOf('tdm', '13min'), $modes->rowOf('csgo', null), $modes->rowOf('knp', null)]);
    }

    #[Test]
    public function a_named_mode_the_arena_saves_gets_a_console_title_and_is_removed_with_its_fork(): void {
        $editor = $this->service(ModeEditor::class);
        $modes = $this->service(ArenaModes::class);

        $editor->saveFork(new ModeFork('tdm', presets: ['saved-1' => new Preset('saved-1', 'Nedělní', ['playTime' => 12])]));

        $saved = $modes->all()['tdm']->presets['saved-1'];
        self::assertSame(['TDM NEDELNI', true], [$saved->title, $saved->rankable]);
        self::assertArrayNotHasKey('saved-1', $editor->central('tdm')?->presets ?? []);

        $editor->saveFork(new ModeFork('tdm'));

        self::assertNull($editor->fork('tdm'));
        self::assertArrayNotHasKey('saved-1', $modes->all()['tdm']->presets);
    }

    #[Test]
    public function a_named_mode_cannot_take_the_title_of_another_mode(): void {
        $editor = $this->service(ModeEditor::class);

        try {
            $editor->saveFork(new ModeFork('tdm', presets: ['saved-1' => new Preset('saved-1', 'Taken', title: 'dm 13')]));
            self::fail('The title of another mode was taken.');
        } catch (InvalidModeSettings) {
        }

        self::assertNull($editor->fork('tdm'));
    }

    #[Test]
    public function the_console_is_asked_only_for_what_differs_from_what_lac_wrote(): void {
        $system = $this->console();
        $modes = $this->service(ArenaModes::class);
        $styles = $this->service(ConsoleStyles::class);
        $tdm = $modes->all()['tdm'];

        $wanted = $styles->wanted($system);
        self::assertCount(38, $wanted);
        self::assertSame(
            ['add' => array_column($wanted, 'title'), 'change' => [], 'remove' => []],
            $styles->changes($system),
        );
        self::assertNull($modes->plainStyle($system, $tdm, null));

        $styles->written($system, []);

        self::assertSame(['add' => [], 'change' => [], 'remove' => []], $styles->changes($system));
        self::assertSame(['TDM', 'TDM 13'], [$modes->plainStyle($system, $tdm, null), $modes->plainStyle($system, $tdm, '13min')]);
        self::assertSame(['modeId' => 1, 'code' => 'tdm', 'preset' => '13min-mines'], $modes->ofStyle($system, 'tdm 13 miny'));
        self::assertNull($modes->ofStyle($system, '00-T-TURNAJ'));

        // A named mode the arena no longer has is removed, a changed length is written again
        $this->service(ModeEditor::class)->saveFork(new ModeFork('tdm', presets: ['13min' => null, '10min' => new Preset('10min', '10 minut', ['playTime' => 11], title: 'TDM 10')]));

        self::assertSame(['add' => [], 'change' => ['TDM 10'], 'remove' => ['TDM 13']], $styles->changes($system));
        $styles->written($system, ['TDM 13']);
        self::assertSame(['add' => [], 'change' => [], 'remove' => []], $styles->changes($system));
    }

    #[Test]
    public function a_game_that_cannot_be_written_falls_back_to_the_plain_style_and_says_how_it_differs(): void {
        $system = $this->console();
        $modes = $this->service(ArenaModes::class);
        $this->service(ConsoleStyles::class)->written($system, []);
        $mode = $modes->all()['tdm'];
        $wanted = new ModeResolver(StandardSettings::schema())
            ->resolve($mode, GameSystem::Evo6, '13min', ['playTime' => 12, 'mines' => true], $modes->layout());

        $fallback = $modes->fallback($system, $mode, '13min', $wanted);

        self::assertNotNull($fallback);
        self::assertSame(['TDM 13', '13min'], [$fallback->title, $fallback->preset]);
        self::assertEquals(
            [new SettingDifference('playTime', 12, 13), new SettingDifference('mines', true, false)],
            $fallback->differences,
        );
    }

    #[Test]
    public function the_cleaning_keeps_the_tournament_styles_and_a_hand_made_style_is_never_written_over(): void {
        $system = $this->console();
        $store = $this->service(ConsoleStyleStore::class);
        $styles = $this->service(ConsoleStyles::class);
        $export = InventedConsole::export([
            InventedConsole::style('00-T-TURNAJ', 'tdm'),
            InventedConsole::style('01-T-DM', 'tdm'),
            InventedConsole::style('CSGO', 'csgo'),
        ]);
        $store->keepBackup((int) $system->id, $export);

        self::assertSame(
            [
                ['title' => '00-T-TURNAJ', 'remove' => false, 'kept' => true],
                ['title' => '01-T-DM', 'remove' => true, 'kept' => false],
                ['title' => 'CSGO', 'remove' => false, 'kept' => false],
            ],
            $styles->cleaning($system),
        );

        $styles->written($system, ['01-T-DM']);
        $store->keepBackup((int) $system->id, InventedConsole::export([InventedConsole::style('SUNDAY', 'tdm')]));
        $this->service(ModeEditor::class)->saveFork(new ModeFork('tdm', presets: ['saved-1' => new Preset('saved-1', 'Sunday')]));

        // "TDM SUNDAY" does not collide, a named mode titled as the hand-made style does
        $styles->wanted($system);
        $this->service(ModeEditor::class)->saveFork(new ModeFork('tdm', presets: ['saved-1' => new Preset('saved-1', 'Sunday', title: 'Sunday')]));
        $this->expectException(RuntimeException::class);
        $styles->wanted($system);
    }

    #[Test]
    public function the_import_saves_nothing_until_approved(): void {
        $system = $this->console(pods: false);
        $this->db->delete('arena_pods', ['1=1']);
        $this->file = tempnam(sys_get_temp_dir(), 'lac-export-') ?: self::fail('No temporary file.');
        file_put_contents($this->file, InventedConsole::export([
            InventedConsole::style('T-DM', 'tdm', 'mines'),
            InventedConsole::style('T-DM-BM', 'tdm'),
            InventedConsole::style('ZAKLADNY-MZ', 'zakladny'),
        ])->json);
        $command = new CommandTester($this->service(ImportStylesCommand::class));

        $command->execute(['export' => $this->file, '--system' => (string) $system->id]);

        self::assertStringContainsString('T-DM => Team deathmatch / S minami', $command->getDisplay());
        self::assertSame([0, 0], [$this->rowCount('console_style_backups'), $this->rowCount('arena_pods')]);

        $command->execute(['export' => $this->file, '--system' => (string) $system->id, '--approve' => true]);

        self::assertSame(1, $this->rowCount('console_style_backups'));
        $installed = array_filter($this->service(ArenaModes::class)->layout()->slots, static fn (PodSlot $slot): bool => $slot->installed);
        self::assertSame([1, 2, 3, 4], array_keys($installed));
    }

    private function console(bool $pods = true): System {
        $this->db->insert('systems', ['name' => 'Evo6', 'type' => 'evo6', 'default' => false, 'active' => true]);
        $system = System::get($this->db->getInsertId());
        if ($pods) {
            $this->service(ModeEditor::class)->saveLayout(InventedConsole::pods());
            self::assertEquals(InventedConsole::pods(), $this->service(ArenaModes::class)->layout());
        }

        return $system;
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function service(string $class): object {
        return App::getServiceByType($class) ?? self::fail('No service ' . $class . '.');
    }
}
