<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Models\System;
use App\Modes\ArenaModes;
use App\Modes\ConsoleStyles;
use App\Modes\ConsoleStyleStore;
use App\Modes\ModeEditor;
use LogicException;
use Lsr\LgDomain\Game\System as GameSystem;
use Lsr\LgDomain\Mode\Fork\ModeFork;
use Lsr\LgDomain\Mode\Fork\SettingOverride;
use Lsr\LgDomain\Mode\ModeResolver;
use Lsr\LgDomain\Mode\Pod\PodLayout;
use Lsr\LgDomain\Mode\Pod\PodSlot;
use Lsr\LgDomain\Mode\Preset;
use Lsr\LgDomain\Mode\Setting\StandardSettings;
use Lsr\LgDomain\Mode\SettingDifference;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\ConsoleWrites;
use Tests\Support\InventedConsole;
use Tests\Support\UnifiedGamesSandbox;

/**
 * What LAC does with a console style in each of its states, the cells of the table in `docs/automatic-modes.md` that
 * {@see ModeCatalogueTest} does not cover. A base mode's styles stop being given here by taking the number of the capture
 * base from the pods: `CAPTURE` and `LAC-CAPTURE` are then no mode's.
 */
final class ConsoleStyleStatesTest extends TestCase
{
    use ConsoleWrites;
    use UnifiedGamesSandbox;

    protected function setUp(): void {
        $this->openSandbox();
    }

    protected function tearDown(): void {
        $this->closeSandbox();
    }

    #[Test]
    public function a_load_between_two_writes_leaves_the_working_style_lacs(): void {
        $system = $this->console();
        [$console] = $this->write($system, [self::tournament()]);
        // A game is loaded into the working style; somebody changes a plain style by hand
        $console = self::changed($console, 'LAC-TDM', InventedConsole::style('LAC-TDM', 'tdm', '13min', ['playTime' => 12]));
        $console = self::changed($console, 'TDM', ['PlayTime' => 7]);

        $list = $this->service(ConsoleStyles::class)->cleaning($system, InventedConsole::export($console));
        self::assertSame(['TDM'], array_column($list, 'title'));

        [$console, $plan] = $this->write($system, $console);
        self::assertSame([[], [], [['TDM', 'tdm', 'own']]], [$plan->change, $plan->remove, self::untouched($plan)]);
        self::assertContains('LAC-TDM', array_column($plan->styles, 'title'));

        // The mode changes: the working style is written with it, whatever a load left there
        $console = self::changed($console, 'LAC-TDM', ['PlayTime' => 9]);
        $this->service(ModeEditor::class)->saveFork(new ModeFork('tdm', settings: ['playTime' => new SettingOverride(11)]));
        self::assertContains('LAC-TDM', $this->plan($system, $console)->change);

        // No mode gives a working style any more: it goes, whatever the last load left in it
        $console = self::changed($console, 'LAC-CAPTURE', ['PlayTime' => 7]);
        $this->withoutCapture();
        $plan = $this->plan($system, $console);
        self::assertContains('LAC-CAPTURE', $plan->remove);
    }

    #[Test]
    public function music_somebody_added_keeps_a_style_until_a_person_decides(): void {
        $system = $this->console();
        [$console] = $this->write($system, [self::tournament()]);
        foreach (['TDM', 'CAPTURE', 'LAC-CAPTURE'] as $title) {
            $console = self::changed($console, $title, ['Mp3Start' => 'nase.mp3']);
        }
        $this->withoutCapture();
        $this->service(ModeEditor::class)->saveFork(new ModeFork('tdm', settings: ['playTime' => new SettingOverride(11)]));

        $plan = $this->plan($system, $console);
        // A style that stays is written as always, its music untouched; one no mode gives is not deleted
        self::assertContains('TDM', $plan->change);
        self::assertSame([], $plan->remove);
        self::assertEqualsCanonicalizing(
            [['CAPTURE', 'capture', 'media'], ['LAC-CAPTURE', 'capture', 'media']],
            self::untouched($plan),
        );

        $list = $this->service(ConsoleStyles::class)->cleaning($system, InventedConsole::export($console));
        self::assertEqualsCanonicalizing(['CAPTURE', 'LAC-CAPTURE'], array_column($list, 'title'));
        self::assertSame([false, false], array_column($list, 'remove'));
        $approved = array_column($list, 'seen', 'title');
        // One of them changed since the person saw it
        $console = self::changed($console, 'LAC-CAPTURE', ['Mp3Start' => 'jine.mp3']);
        [$console, $plan] = $this->write($system, $console, $approved);

        self::assertSame(['CAPTURE'], $plan->remove);
        self::assertSame([['LAC-CAPTURE', null, 'changed']], self::untouched($plan));

        // A value the reading holds only in part: no decision deletes it
        $console = self::changed($console, 'LAC-CAPTURE', ['Mp3Start' => 'C:\\Users\\…\\song.mp3']);
        $list = $this->service(ConsoleStyles::class)->cleaning($system, InventedConsole::export($console));
        self::assertSame([['LAC-CAPTURE', false]], array_map(static fn (array $style): array => [$style['title'], $style['restorable']], $list));
        $plan = $this->plan($system, $console, array_column($list, 'seen', 'title'));
        self::assertSame([[], [['LAC-CAPTURE', null, 'partial']]], [$plan->remove, self::untouched($plan)]);
    }

    #[Test]
    public function the_first_cleaning_does_not_tick_a_style_with_added_music(): void {
        $system = $this->console();
        $list = $this->service(ConsoleStyles::class)->cleaning($system, InventedConsole::export([
            InventedConsole::style('NASE', 'tdm'),
            InventedConsole::style('NASE S HUDBOU', 'tdm', columns: ['Mp3Start' => 'nase.mp3']),
        ]));

        self::assertSame([true, false], array_column($list, 'remove'));
    }

    #[Test]
    public function the_next_reading_confirms_what_arrived_of_a_write_without_an_answer(): void {
        $system = $this->console();
        $styles = $this->service(ConsoleStyles::class);
        $this->withoutCapture();
        [$before] = $this->write($system, [self::tournament()]);
        $this->service(ModeEditor::class)->saveLayout(InventedConsole::pods());
        $plan = $this->plan($system, $before);
        $styles->sending($system, $plan);
        // It arrived, the answer did not, and a game is loaded before LAC reads the console again
        $after = self::changed(InventedConsole::synced($before, $plan), 'LAC-CAPTURE', ['PlayTime' => 7]);
        self::assertNotContains('CAPTURE', $this->writtenTitles($system));

        $next = $this->plan($system, $after);

        self::assertSame([[], [], []], [$next->add, $next->change, $next->untouched]);
        self::assertContains('CAPTURE', $this->writtenTitles($system));
        self::assertContains('LAC-CAPTURE', $this->writtenTitles($system));

        // A deletion: not arrived it is sent again, arrived the style is forgotten
        $this->withoutCapture();
        $deletion = $this->plan($system, $after);
        $styles->sending($system, $deletion);
        self::assertSame($deletion->remove, $this->plan($system, $after)->remove);
        $styles->sending($system, $deletion);
        $gone = InventedConsole::synced($after, $deletion);
        $this->plan($system, $gone);
        self::assertNotContains('CAPTURE', $this->writtenTitles($system));

        // A style made by hand under the title of a deleted one is not LAC's
        $gone[] = InventedConsole::style('LAC-CAPTURE', 'tdm');
        self::assertSame([], $this->plan($system, $gone)->remove);
    }

    #[Test]
    public function a_person_gives_a_style_back_to_lac_after_the_first_write(): void {
        $system = $this->console();
        [$console] = $this->write($system, [self::tournament(), InventedConsole::style('NASE', 'tdm')], []);
        $console = self::changed($console, 'TDM', ['PlayTime' => 7]);

        // Only the style that stands in LAC's way is listed, and nothing is ticked
        $list = $this->service(ConsoleStyles::class)->cleaning($system, InventedConsole::export($console));
        self::assertSame(
            [['TDM', false, true]],
            array_map(static fn (array $style): array => [$style['title'], $style['remove'], $style['needed']], $list),
        );
        // A style that stands in nobody's way is not deleted after the first cleaning, whatever is sent
        $nase = InventedConsole::export($console)->fingerprint('NASE');
        [$console, $plan] = $this->write($system, $console, array_column($list, 'seen', 'title') + ['NASE' => $nase]);

        self::assertSame([['TDM'], []], [$plan->change, $plan->remove]);
        self::assertSame([['NASE', null, 'own']], self::untouched($plan));
        self::assertTrue($this->plan($system, $console)->changesNothing());
    }

    #[Test]
    public function a_style_deleted_by_hand_is_added_again_or_forgotten(): void {
        $system = $this->console();
        [$console] = $this->write($system, [self::tournament()]);
        $console = array_values(array_filter($console, static fn (array $style): bool => ! in_array($style['Title'], ['TDM', 'CAPTURE'], true)));
        $this->withoutCapture();

        [, $plan] = $this->write($system, $console);

        self::assertSame(['TDM'], $plan->add);
        self::assertNotContains('CAPTURE', $plan->remove);
        self::assertNotContains('CAPTURE', $this->writtenTitles($system));
    }

    #[Test]
    public function a_hand_changed_style_does_not_keep_its_mode_from_being_changed(): void {
        $system = $this->console();
        $named = static fn (int $time): ModeFork => new ModeFork('tdm', presets: ['saved-1' => new Preset('saved-1', 'Neděle', ['playTime' => $time], title: 'TDM NEDELE')]);
        $this->service(ModeEditor::class)->saveFork($named(11));
        [$console] = $this->write($system, [self::tournament()]);
        $this->plan($system, self::changed($console, 'TDM NEDELE', ['PlayTime' => 7]));

        $this->service(ModeEditor::class)->saveFork($named(12));

        self::assertSame(12, $this->service(ArenaModes::class)->all()['tdm']->presets['saved-1']->settings['playTime']);
    }

    #[Test]
    public function the_console_never_gets_more_styles_than_it_takes(): void {
        $system = $this->console();
        $console = [];
        for ($i = 1; $i <= 70; $i++) {
            $console[] = InventedConsole::style('NASE ' . $i, 'tdm');
        }

        $this->refused(fn () => $this->plan($system, $console), 'takes 98');

        // Room made by the first cleaning
        $list = $this->service(ConsoleStyles::class)->cleaning($system, InventedConsole::export($console));
        self::assertCount(70, $this->plan($system, $console, self::approved($list))->remove);
    }

    #[Test]
    public function a_look_at_an_old_export_changes_nothing(): void {
        $system = $this->console();
        $store = $this->service(ConsoleStyleStore::class);
        $styles = $this->service(ConsoleStyles::class);
        [$console] = $this->write($system, [self::tournament()]);
        $this->withoutCapture();
        $styles->sending($system, $this->plan($system, $console));
        $state = static fn (): array => [$store->latest((int) $system->id), $store->written((int) $system->id)];
        $before = $state();

        $preview = $styles->preview($system, InventedConsole::export([self::tournament()]));
        $styles->previewCleaning($system, InventedConsole::export([self::tournament()]));

        self::assertNotSame([], $preview->add);
        self::assertEquals($before, $state());
        $this->expectException(LogicException::class);
        $styles->sending($system, $preview);
    }

    #[Test]
    public function after_the_way_back_no_style_is_lacs(): void {
        $system = $this->console();
        [$console] = $this->write($system, [self::tournament()]);
        $this->service(ConsoleStyleStore::class)->forget((int) $system->id);
        $this->withoutCapture();

        $plan = $this->plan($system, $console);

        self::assertSame([[], []], [$plan->remove, $plan->change]);
        self::assertContains(['TDM', 'tdm', 'own'], self::untouched($plan));
        // A working style is nobody's without its record either
        self::assertContains(['LAC-TDM', 'tdm', 'own'], self::untouched($plan));
        // And the console is set up as for the first time: every style is a person's to decide
        $list = $this->service(ConsoleStyles::class)->cleaning($system, InventedConsole::export($console));
        self::assertCount(count($console), $list);
    }

    #[Test]
    public function a_fallback_is_compared_with_what_the_console_holds(): void {
        $system = $this->console();
        $modes = $this->service(ArenaModes::class);
        $this->write($system, [self::tournament()]);
        // The mode changes, the console is not written yet
        $this->service(ModeEditor::class)->saveFork(new ModeFork('tdm', settings: ['lives' => new SettingOverride(3)]));
        $mode = $modes->all()['tdm'];
        $wanted = new ModeResolver(StandardSettings::schema())->resolve($mode, GameSystem::Evo6, null, [], $modes->layout());

        $fallback = $modes->fallback($system, $mode, null, $wanted);

        self::assertNotNull($fallback);
        self::assertEquals([new SettingDifference('lives', 3, 999)], $fallback->differences);
    }

    /** The pods without the number of the capture base: no style of Capture can then be built */
    private function withoutCapture(): void {
        $this->service(ModeEditor::class)->saveLayout(new PodLayout(array_map(
            static fn (PodSlot $slot): PodSlot => new PodSlot($slot->index, $slot->name, installed: $slot->installed, role: $slot->role, types: array_diff_key($slot->types, [8 => true])),
            InventedConsole::pods()->slots,
        )));
    }

    /** @return list<string> */
    private function writtenTitles(System $system): array {
        return array_column($this->service(ConsoleStyleStore::class)->written((int) $system->id), 'title');
    }

    /**
     * The console's styles with these columns of one style set, as by a person or a load.
     *
     * @param list<array<string, bool|int|string>> $console
     * @param array<string, bool|int|string>       $columns
     *
     * @return list<array<string, bool|int|string>>
     */
    private static function changed(array $console, string $title, array $columns): array {
        self::assertContains($title, array_column($console, 'Title'));

        return array_map(static fn (array $style): array => $style['Title'] === $title ? $columns + $style : $style, $console);
    }
}
