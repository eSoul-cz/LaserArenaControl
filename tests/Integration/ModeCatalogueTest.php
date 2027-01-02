<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Cli\Commands\Modes\CleaningCommand;
use App\Cli\Commands\Modes\ImportStylesCommand;
use App\Models\System;
use App\Modes\ArenaModes;
use App\Modes\CatalogueSeeder;
use App\Modes\ConsoleStyles;
use App\Modes\ConsoleStyleStore;
use App\Modes\ModeEditor;
use App\Modes\StylePlan;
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
    public function the_console_is_asked_only_for_what_differs_from_what_it_holds(): void {
        $system = $this->console();
        $modes = $this->service(ArenaModes::class);
        $tdm = $modes->all()['tdm'];

        [$console, $plan] = $this->write($system, [self::tournament()]);

        self::assertSame(array_column($plan->styles, 'title'), $plan->add);
        self::assertTrue($plan->needsClosedConsole());
        self::assertTrue($this->plan($system, $console)->changesNothing());
        self::assertSame(['TDM', 'TDM 13'], [$modes->plainStyle($system, $tdm, null), $modes->plainStyle($system, $tdm, '13min')]);
        self::assertSame(['modeId' => 1, 'code' => 'tdm', 'preset' => '13min-mines'], $modes->ofStyle($system, 'tdm 13 miny'));
        self::assertNull($modes->ofStyle($system, '00-T-TURNAJ'));

        // A named mode the arena no longer has is removed, a changed length is written again
        $this->service(ModeEditor::class)->saveFork(new ModeFork('tdm', presets: ['13min' => null, '10min' => new Preset('10min', '10 minut', ['playTime' => 11], title: 'TDM 10')]));
        [$console, $plan] = $this->write($system, $console);

        self::assertSame([[], ['TDM 10'], ['TDM 13']], [$plan->add, $plan->change, $plan->remove]);
        self::assertTrue($this->plan($system, $console)->changesNothing());

        // The named mode comes back: nothing LAC once removed counts as somebody's own
        $this->service(ModeEditor::class)->saveFork(new ModeFork('tdm'));
        $plan = $this->plan($system, $console);

        self::assertSame([['TDM 13'], []], [$plan->add, $plan->untouched]);
    }

    #[Test]
    public function the_first_cleaning_replaces_a_hand_made_style_whose_title_lac_needs(): void {
        $system = $this->console();
        $store = $this->service(ConsoleStyleStore::class);
        $styles = $this->service(ConsoleStyles::class);
        $console = [
            self::tournament(),
            InventedConsole::style('01-T-DM', 'tdm'),
            InventedConsole::style('Csgo', 'csgo', columns: ['StartTime' => 99]),
        ];
        $store->keepBackup((int) $system->id, InventedConsole::export($console));

        $list = $styles->cleaning($system);
        self::assertSame(
            [['00-T-TURNAJ', false, true, false], ['01-T-DM', true, false, false], ['Csgo', true, false, true]],
            array_map(static fn (array $style): array => [$style['title'], $style['remove'], $style['kept'], $style['needed']], $list),
        );
        // A game played since the list was made changes a high score, not the decision
        $console[2]['HighScore'] = 1234;
        [$console, $plan] = $this->write($system, $console, self::approved($list));

        self::assertSame(['01-T-DM'], $plan->remove);
        self::assertContains('CSGO', $plan->change);
        self::assertSame([], $plan->untouched);
        self::assertTrue($this->plan($system, $console, self::approved($list))->changesNothing());
        self::assertSame('CSGO', $this->service(ArenaModes::class)->plainStyle($system, $this->service(ArenaModes::class)->all()['csgo'], null));
        self::assertSame(['00-t-turnaj' => '00-T-TURNAJ'], $store->foreignTitles((int) $system->id));
        $this->refused(static fn () => $styles->cleaning($system), 'only once');
    }

    #[Test]
    public function a_style_of_somebodys_own_is_neither_written_over_nor_deleted_without_their_decision(): void {
        $system = $this->console();
        $store = $this->service(ConsoleStyleStore::class);
        $styles = $this->service(ConsoleStyles::class);
        $console = [
            self::tournament(),
            InventedConsole::style('CSGO', 'csgo', columns: ['StartTime' => 99]),
            InventedConsole::style('OLD ONE', 'tdm'),
            // The program hides the user's folder: this value could not be put back
            InventedConsole::style('OUR MUSIC', 'tdm', columns: ['GameMusic' => 'C:\\Users\\…\\song.mp3']),
        ];
        $store->keepBackup((int) $system->id, InventedConsole::export($console));
        $list = $styles->cleaning($system);
        self::assertSame([false, false], [$list[3]['remove'], $list[3]['restorable']]);

        // Nothing decided: nothing touched, and LAC writes no CSGO of its own
        $plan = $this->plan($system, $console);
        self::assertSame([], $plan->remove);
        self::assertSame([['CSGO', 'csgo', 'own']], self::untouched($plan));
        self::assertNotContains('CSGO', array_column($plan->styles, 'title'));

        // Changed since it was listed, or not restorable: a decision does not apply
        $approved = self::approved($list) + ['OUR MUSIC' => $list[3]['seen'], '00-T-TURNAJ' => $list[0]['seen']];
        $console[2]['PlayTime'] = 7;
        $plan = $this->plan($system, $console, $approved);
        self::assertSame([], $plan->remove);
        self::assertContains('CSGO', array_column($plan->styles, 'title'));
        self::assertEqualsCanonicalizing(
            [['OLD ONE', null, 'changed'], ['OUR MUSIC', null, 'partial'], ['00-T-TURNAJ', null, 'tournament']],
            self::untouched($plan),
        );
    }

    #[Test]
    public function a_style_is_lacs_only_while_the_console_holds_what_lac_wrote(): void {
        $system = $this->console();
        $store = $this->service(ConsoleStyleStore::class);
        [$console] = $this->write($system, [self::tournament()]);
        // Staff change one of LAC's styles and rename another; a mode's removal and a new value must not touch them
        $console = array_map(static fn (array $style): array => match ($style['Title']) {
            'TDM 13' => ['PlayTime' => 7] + $style,
            'CSGO'   => ['Title' => 'CSGO NEDELE'] + $style,
            default  => $style,
        }, $console);
        $this->service(ModeEditor::class)->saveFork(new ModeFork('tdm', presets: ['13min' => null]));

        $plan = $this->plan($system, $console);

        self::assertSame([[], ['CSGO'], []], [$plan->remove, $plan->add, $plan->change]);
        self::assertSame([], $plan->untouched);

        // A style made by hand under a title a named mode gets later
        $console[] = InventedConsole::style('TDM NEDELE', 'tdm');
        $this->service(ModeEditor::class)->saveFork(new ModeFork('tdm', presets: ['saved-1' => new Preset('saved-1', 'Neděle', title: 'TDM NEDELE')]));
        $plan = $this->plan($system, $console);

        self::assertContains(['TDM NEDELE', 'tdm', 'own'], self::untouched($plan));
        self::assertNotContains('TDM NEDELE', array_column($plan->styles, 'title'));

        // LAC's database restored from before the first write: everything on the console is somebody's own
        $store->forget((int) $system->id);
        $plan = $this->plan($system, $console);

        self::assertSame([[], []], [$plan->remove, $plan->change]);
        self::assertContains(['TDM', 'tdm', 'own'], self::untouched($plan));
    }

    #[Test]
    public function a_write_without_an_answer_leaves_lac_knowing_its_styles_either_way(): void {
        $system = $this->console();
        $styles = $this->service(ConsoleStyles::class);
        [$before] = $this->write($system, [self::tournament()]);
        $this->service(ModeEditor::class)->saveFork(new ModeFork('tdm', presets: ['10min' => new Preset('10min', '10 minut', ['playTime' => 11], title: 'TDM 10')]));
        $plan = $this->plan($system, $before);
        $styles->sending($system, $plan);
        $after = InventedConsole::synced($before, $plan);

        // The console took it, or it did not: both readings are of LAC's own styles
        self::assertTrue($this->plan($system, $after)->changesNothing());
        $again = $this->plan($system, $before);
        self::assertSame([['TDM 10'], []], [$again->change, $again->untouched]);

        // Sent once more, and this time nothing arrives: the values the console still holds stay known
        $styles->sending($system, $this->plan($system, $after));
        self::assertTrue($this->plan($system, $after)->changesNothing());
    }

    #[Test]
    public function a_game_that_cannot_be_written_falls_back_to_the_plain_style_and_says_how_it_differs(): void {
        $system = $this->console();
        $modes = $this->service(ArenaModes::class);
        $this->write($system, [self::tournament()]);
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
    public function the_cleaning_command_says_what_is_deleted_replaced_and_kept(): void {
        $system = $this->console();
        $this->file = tempnam(sys_get_temp_dir(), 'lac-export-') ?: self::fail('No temporary file.');
        file_put_contents($this->file, InventedConsole::export([self::tournament(), InventedConsole::style('01-T-DM', 'tdm'), InventedConsole::style('CSGO', 'csgo')])->json);
        $command = new CommandTester($this->service(CleaningCommand::class));

        $command->execute(['export' => $this->file, '--system' => (string) $system->id]);

        self::assertSame(0, $command->getStatusCode(), $command->getDisplay());
        self::assertStringContainsString("Delete: 1\n  01-T-DM\nReplace with LAC's style of the same title: 1\n  CSGO\nKeep (tournament styles): 1", $command->getDisplay());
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
     * One write of LAC to a console that holds these styles, confirmed.
     *
     * @param list<array<string, bool|int|string>> $console
     * @param array<string, string>                $approved
     *
     * @return array{0: list<array<string, bool|int|string>>, 1: StylePlan} The console afterwards, and the plan
     */
    private function write(System $system, array $console, array $approved = []): array {
        $styles = $this->service(ConsoleStyles::class);
        $plan = $this->plan($system, $console, $approved);
        $styles->sending($system, $plan);
        $console = InventedConsole::synced($console, $plan);
        $styles->written($system);

        return [$console, $plan];
    }

    /**
     * @param list<array<string, bool|int|string>> $console
     * @param array<string, string>                $approved
     */
    private function plan(System $system, array $console, array $approved = []): StylePlan {
        return $this->service(ConsoleStyles::class)->plan($system, InventedConsole::export($console), $approved);
    }

    /** @return array<string, bool|int|string> */
    private static function tournament(): array {
        return InventedConsole::style('00-T-TURNAJ', 'tdm');
    }

    /**
     * The list as a person approves it without changing a tick.
     *
     * @param list<array{title: string, remove: bool, seen: string}> $list
     *
     * @return array<string, string>
     */
    private static function approved(array $list): array {
        return array_column(array_filter($list, static fn (array $style): bool => $style['remove']), 'seen', 'title');
    }

    /** @return list<array{0: string, 1: ?string, 2: string}> */
    private static function untouched(StylePlan $plan): array {
        return array_map(static fn (array $style): array => [$style['title'], $style['code'], $style['reason']], $plan->untouched);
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
