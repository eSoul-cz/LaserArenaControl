<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Cli\Commands\Modes\CleaningCommand;
use App\Cli\Commands\Modes\ImportStylesCommand;
use App\Models\System;
use App\Modes\ArenaModes;
use App\Modes\CatalogueSeeder;
use App\Modes\ConsoleExport;
use App\Modes\ConsoleStyles;
use App\Modes\ConsoleStyleStore;
use App\Modes\ModeEditor;
use InvalidArgumentException;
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
use Symfony\Component\Console\Output\BufferedOutput;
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
        $store = $this->service(ConsoleStyleStore::class);
        // A new console: read, and it holds nothing
        $store->keepBackup((int) $system->id, InventedConsole::export([]));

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
        // Read before the write, with the style LAC is about to remove
        $store->keepBackup((int) $system->id, InventedConsole::export([InventedConsole::style('TDM 13', 'tdm', '13min')]));
        $styles->written($system, ['TDM 13']);
        self::assertSame(['add' => [], 'change' => [], 'remove' => []], $styles->changes($system));

        // The named mode comes back: the older reading still holds its style, which LAC itself wrote
        $this->service(ModeEditor::class)->saveFork(new ModeFork('tdm'));

        self::assertSame(['TDM 13'], $styles->changes($system)['add']);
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
    public function a_style_lac_did_not_write_is_neither_written_over_nor_deleted_without_a_verified_copy(): void {
        $system = $this->console();
        $store = $this->service(ConsoleStyleStore::class);
        $styles = $this->service(ConsoleStyles::class);
        $styleList = [
            InventedConsole::style('00-T-TURNAJ', 'tdm'),
            InventedConsole::style('01-T-DM', 'tdm'),
            InventedConsole::style('CSGO', 'csgo'),
            ['Title' => 'HALF READ'],
        ];
        $this->refused(static fn () => $styles->wanted($system), 'Read the console');
        $store->keepBackup((int) $system->id, InventedConsole::export($styleList));

        // Also before the first write: LAC would write its own "CSGO" over somebody's
        $this->refused(static fn () => $styles->wanted($system), 'CSGO that LAC did not write');
        self::assertSame(
            [
                ['title' => '00-T-TURNAJ', 'remove' => false, 'kept' => true, 'restorable' => true],
                ['title' => '01-T-DM', 'remove' => true, 'kept' => false, 'restorable' => true],
                ['title' => 'CSGO', 'remove' => true, 'kept' => false, 'restorable' => true],
                ['title' => 'HALF READ', 'remove' => false, 'kept' => false, 'restorable' => false],
            ],
            $styles->cleaning($system),
        );

        // Deleted only after a second reading matched the kept one
        $remove = ['01-T-DM', 'CSGO'];
        $this->refused(static fn () => $styles->wanted($system, $remove), 'read once more');
        $changed = $styleList;
        $changed[1]['PlayTime'] = 7;
        $this->refused(static fn () => $styles->verifyBackup($system, InventedConsole::export($changed)), '01-T-DM');
        $this->refused(static fn () => $styles->wanted($system, $remove), 'read once more');
        $styles->verifyBackup($system, InventedConsole::export($styleList));

        self::assertCount(38, $styles->wanted($system, $remove));
        $this->refused(static fn () => $styles->wanted($system, ['CSGO', '00-T-TURNAJ']), 'tournament');
        $this->refused(static fn () => $styles->wanted($system, ['CSGO', 'HALF READ']), 'only in part');
        $this->refused(static fn () => $styles->wanted($system, ['CSGO', 'NEVER READ']), 'not in the kept reading');

        $styles->written($system, $remove);

        $this->refused(static fn () => $styles->cleaning($system), 'only once');
        $this->expectException(InvalidArgumentException::class);
        $store->keepBackup((int) $system->id, ConsoleExport::fromArray(['format' => ConsoleExport::FORMAT, 'system' => 'evo5', 'styles' => []]));
    }

    #[Test]
    public function a_named_mode_never_takes_the_title_of_a_hand_made_or_tournament_style(): void {
        $system = $this->console();
        $editor = $this->service(ModeEditor::class);
        $this->service(ConsoleStyleStore::class)->keepBackup((int) $system->id, InventedConsole::export([
            InventedConsole::style('TDM NEDELE', 'tdm'),
            InventedConsole::style('SUNDAY', 'tdm'),
        ]));

        $this->refused(static fn () => $editor->saveFork(new ModeFork('tdm', presets: ['saved-1' => new Preset('saved-1', 'Turnaj')])), 'tournament');
        $this->refused(static fn () => $editor->saveFork(new ModeFork('tdm', presets: ['saved-1' => new Preset('saved-1', 'Taken', title: 'Sunday')])), 'LAC did not write');
        $editor->saveFork(new ModeFork('tdm', presets: ['saved-1' => new Preset('saved-1', 'Neděle')]));

        self::assertSame('TDM NEDELE 2', $this->service(ArenaModes::class)->all()['tdm']->presets['saved-1']->title);
    }

    #[Test]
    public function the_cleaning_command_compares_a_second_reading_with_the_kept_one(): void {
        $system = $this->console();
        $this->file = tempnam(sys_get_temp_dir(), 'lac-export-') ?: self::fail('No temporary file.');
        file_put_contents($this->file, InventedConsole::export([InventedConsole::style('01-T-DM', 'tdm')])->json);
        $command = new CommandTester($this->service(CleaningCommand::class));

        $command->execute(['export' => $this->file, '--system' => (string) $system->id]);
        self::assertStringContainsString('Nothing may be deleted', $command->getDisplay());

        $command->execute(['--system' => (string) $system->id, '--again' => $this->file]);

        self::assertSame(0, $command->getStatusCode(), $command->getDisplay());
        self::assertStringContainsString('a second reading matched', $command->getDisplay());
    }

    #[Test]
    public function the_install_says_which_rows_are_no_mode_of_the_release(): void {
        $this->db->insert('game_modes', ['name' => 'Naše hra', 'type' => 'TEAM', 'load_name' => 'X']);
        $output = new BufferedOutput();

        self::assertTrue(CatalogueSeeder::install(output: $output));

        self::assertStringContainsString('"Naše hra" is no mode of the release', $output->fetch());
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
            InventedConsole::style('OUR CSGO', 'csgo', columns: ['StartTime' => 99]),
        ])->json);
        $command = new CommandTester($this->service(ImportStylesCommand::class));

        $command->execute(['export' => $this->file, '--system' => (string) $system->id]);

        self::assertStringContainsString('T-DM => Team deathmatch / S minami', $command->getDisplay());
        self::assertStringContainsString('to keep: none', $command->getDisplay());
        self::assertSame([0, 0], [$this->rowCount('console_style_backups'), $this->rowCount('arena_pods')]);

        self::assertNull($this->service(ModeEditor::class)->fork('csgo'));
        $command->execute(['export' => $this->file, '--system' => (string) $system->id, '--approve' => true, '--differences' => ['csgo=OUR CSGO']]);

        self::assertSame(99, $this->service(ModeEditor::class)->fork('csgo')?->settings['startTime']->value);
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

    /** @param callable(): mixed $action */
    private function refused(callable $action, string $why): void {
        try {
            $action();
        } catch (RuntimeException | InvalidModeSettings $e) {
            self::assertStringContainsString($why, $e->getMessage());
            return;
        }
        self::fail('Not refused: ' . $why);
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
