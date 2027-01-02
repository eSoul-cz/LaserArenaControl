<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Modes\Import\ColumnDifference;
use App\Modes\Import\ImportedStyle;
use App\Modes\Import\ImportReport;
use App\Modes\Import\ImportReportText;
use App\Modes\Import\ImportStatus;
use App\Modes\Import\PodProposal;
use App\Modes\Import\StyleImport;
use InvalidArgumentException;
use Lsr\LgDomain\Mode\GameMode;
use Lsr\LgDomain\Mode\Pod\PodLayout;
use Lsr\LgDomain\Mode\Pod\PodRole;
use Lsr\LgDomain\Mode\Pod\PodSlot;
use Lsr\LgDomain\Mode\Pod\PodUse;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\InventedConsole;

final class ConsoleStyleImportTest extends TestCase
{
    #[Test]
    public function the_pods_are_read_from_the_styles_with_the_consoles_own_numbers(): void {
        $layout = PodProposal::from(InventedConsole::export($this->styles()));

        self::assertSame(
            [
                1 => ['Sal', PodRole::Mine, [0 => 3, 1 => 5, 4 => 4]],
                2 => ['Extra', PodRole::Bonus, [0 => 3, 1 => 5, 4 => 4]],
                3 => ['Mina nahore', PodRole::BaseTop, [0 => 3, 1 => 5, 4 => 4]],
                4 => ['Mina dole', PodRole::BaseBottom, [0 => 3, 1 => 5, 4 => 4]],
            ],
            array_map(
                static fn (PodSlot $slot): array => [$slot->name, $slot->role, $slot->types],
                array_filter($layout->slots, static fn (PodSlot $slot): bool => $slot->installed),
            ),
        );
    }

    #[Test]
    public function no_pod_number_or_role_is_proposed_without_evidence(): void {
        // Nothing says which of the two numbers is "off": no style exists both with and without mines
        $layout = PodProposal::from(InventedConsole::export([
            InventedConsole::style('T-DM BEZ MIN', 'tdm'),
            InventedConsole::style('S-DM BEZ MIN', 'dm'),
            InventedConsole::style('T-DM', 'tdm', 'mines'),
        ]));

        foreach ($layout->slots as $slot) {
            self::assertSame([], $slot->types, $slot->name);
            self::assertNull($slot->role, $slot->name);
        }

        // A switched-off pod says nothing: it is no base, whatever preset the style keeps for it
        $bases = PodProposal::from(InventedConsole::export([
            InventedConsole::style('ZAKLADNY-MZ', 'zakladny', columns: ['MineOn02' => false, 'MineType02' => 4, 'MineName02' => 'Extra horni']),
        ]));
        self::assertSame(
            [2 => null, 3 => PodRole::BaseTop, 4 => PodRole::BaseBottom],
            [2 => $bases->slots[2]->role, 3 => $bases->slots[3]->role, 4 => $bases->slots[4]->role],
        );
    }

    #[Test]
    public function a_pod_that_was_off_somewhere_is_not_proposed_as_an_extra_one(): void {
        $layout = PodProposal::from(InventedConsole::export([
            InventedConsole::style('T-DM', 'tdm', 'mines'),
            InventedConsole::style('T-DM-BM', 'tdm'),
            // Set to "off" in one style and switched off in the other: it may be a mine, so a person says
            InventedConsole::style('S-DM', 'dm', 'mines', ['mines' => true], ['MineOn02' => false]),
            InventedConsole::style('S-DM-BM', 'dm', columns: ['MineOn02' => true, 'MineType02' => 3]),
            // Never switched on: its name is no evidence that it is there
            InventedConsole::style('T-DM-13', 'tdm', '13min', columns: ['MineName05' => 'Stara', 'MineOn05' => false, 'MineType05' => 1]),
        ]));

        self::assertNull($layout->slots[2]->role);
        self::assertTrue($layout->slots[2]->installed);
        self::assertFalse($layout->slots[5]->installed);
    }

    #[Test]
    public function a_pod_that_is_not_on_both_with_and_without_mines_is_no_evidence(): void {
        // Without mines the mine pods are switched off, and another pod runs something of its own
        $layout = PodProposal::from(InventedConsole::export([
            InventedConsole::style('T-DM', 'tdm', 'mines'),
            InventedConsole::style('T-DM-BM', 'tdm', columns: ['MineOn01' => false, 'MineOn03' => false, 'MineOn04' => false, 'MineOn02' => true, 'MineType02' => 7]),
        ]));

        foreach ($layout->slots as $slot) {
            self::assertArrayNotHasKey(0, $slot->types, $slot->name);
            self::assertArrayNotHasKey(PodUse::MINE, $slot->types, $slot->name);
        }
    }

    #[Test]
    public function a_preset_the_arena_has_not_numbered_is_never_taken_for_the_catalogues_number(): void {
        $pods = InventedConsole::pods();
        $layout = new PodLayout(array_map(
            static fn (PodSlot $slot): PodSlot => new PodSlot($slot->index, $slot->name, $slot->location, $slot->installed, $slot->role, array_diff_key($slot->types, [PodUse::MINE => 0])),
            $pods->slots,
        ));
        // The console's mine pods are set to preset 1, which is the catalogue's number of a mine
        $export = InventedConsole::export([InventedConsole::style('T-DM', 'tdm', 'mines', columns: ['MineType01' => 1, 'MineType03' => 1, 'MineType04' => 1])]);

        $style = $this->style(new StyleImport()->report($export, InventedConsole::modes(), $layout), 'T-DM');

        self::assertSame(ImportStatus::None, $style->status);
    }

    #[Test]
    public function every_style_is_played_by_a_mode_a_change_for_one_game_or_is_reported(): void {
        $report = $this->report();

        $found = [];
        foreach ($report->styles as $style) {
            $found[$style->title] = [$style->status, $style->code, $style->preset, $style->adjustments];
        }
        self::assertSame(
            [
                'T-DM'             => [ImportStatus::Same, 'tdm', 'mines', []],
                'T-DM-BM'          => [ImportStatus::Same, 'tdm', null, []],
                'T-DM-12'          => [ImportStatus::Variation, 'tdm', 'mines', ['playTime' => 12]],
                'T-DM-13-BM-H3S'   => [ImportStatus::Variation, 'tdm', '13min', ['hitstreakOn' => true, 'hitstreakLength' => 3]],
                'T-TMA-BM'         => [ImportStatus::Same, 'tdm', 'tma', []],
                'ZAKLADNY-MZ'      => [ImportStatus::Same, 'zakladny', null, []],
                // What the hit streak would give does nothing while it is off
                'SURVIVAL'         => [ImportStatus::Variation, 'survival-team', null, ['hitstreakOn' => false]],
                // A mine pod switched off does what the release's "off" preset does
                'T-DM-BM-OFF'      => [ImportStatus::Same, 'tdm', null, []],
                'OUR CSGO'         => [ImportStatus::None, null, null, []],
                'FREE PLAY'        => [ImportStatus::None, null, null, []],
                '00-T-TURNAJ'      => [ImportStatus::Tournament, null, null, []],
            ],
            $found,
        );
        $csgo = $this->style($report, 'OUR CSGO');
        self::assertSame(['No mode plays it as it is.', 'csgo'], [$csgo->reason, $csgo->nearestCode]);
        self::assertEquals(
            [new ColumnDifference('StartTime', '99', '40'), new ColumnDifference('GunSensor', '0', '1')],
            $csgo->differences,
        );
        // Nothing of the arena is taken over on its own
        self::assertSame([], $report->forks);
    }

    #[Test]
    public function a_style_without_a_kind_of_game_or_played_equally_by_two_modes_is_not_recognised(): void {
        $twin = InventedConsole::modes()['tdm']->toArray();
        $twin['code'] = 'tdm-twin';
        $modes = InventedConsole::modes() + ['tdm-twin' => GameMode::fromArray($twin)];
        $export = InventedConsole::export([
            InventedConsole::style('T-DM-BM', 'tdm'),
            InventedConsole::style('T-DM', 'tdm', 'mines'),
            ['Title' => 'ONLY A TITLE'],
            InventedConsole::style('ODD', 'tdm', columns: ['FormatNumber' => 77]),
        ]);

        $report = new StyleImport()->report($export, $modes, PodProposal::from($export));

        foreach (['T-DM-BM' => 'Several modes play it equally: tdm, tdm-twin.', 'ONLY A TITLE' => 'kind of game', 'ODD' => 'kind of game'] as $title => $reason) {
            $style = $this->style($report, $title);
            self::assertSame([ImportStatus::None, null], [$style->status, $style->code], $title);
            self::assertStringContainsString($reason, (string) $style->reason, $title);
        }
    }

    #[Test]
    public function the_arenas_differences_come_only_from_the_style_a_person_names(): void {
        $export = InventedConsole::export($this->styles());
        $layout = PodProposal::from($export);

        $report = new StyleImport()->report($export, InventedConsole::modes(), $layout, ['csgo' => 'our csgo']);

        self::assertSame(['csgo' => 'OUR CSGO'], $report->forkSources);
        self::assertSame(99, $report->forks['csgo']->settings['startTime']->value);
        self::assertSame(['evo6' => ['GunSensor' => false]], $report->forks['csgo']->advanced);
        self::assertSame([], $report->notKept);

        // A value the setting refuses is named, not silently left out
        $odd = InventedConsole::export([InventedConsole::style('ODD CSGO', 'csgo', columns: ['StartTime' => 100000])]);
        $refused = new StyleImport()->report($odd, InventedConsole::modes(), $layout, ['csgo' => 'ODD CSGO']);
        self::assertSame([[], ['csgo' => ['StartTime']]], [$refused->forks, $refused->notKept]);
        $listed = new ImportReportText(InventedConsole::modes())->forks($report);
        self::assertContains('  Preparation time: 99', $listed);
        self::assertStringContainsString('OUR CSGO', $listed[0]);

        // A team style cannot be the arena's solo deathmatch
        $this->expectException(InvalidArgumentException::class);
        new StyleImport()->report($export, InventedConsole::modes(), $layout, ['dm' => 'T-DM']);
    }

    #[Test]
    public function the_report_says_in_words_what_differs(): void {
        $report = $this->report();

        $lines = new ImportReportText(InventedConsole::modes())->styles($report);

        self::assertContains('  T-DM-12 => Team deathmatch / S minami (game length 12)', $lines);
        self::assertContains('      Preparation time: the console has 99, LAC writes 40', $lines);
        self::assertContains('      No mode plays it as it is. Nearest: CSGO.', $lines);
        self::assertContains('  FREE PLAY', $lines);
        self::assertContains('  Deathmatch', $lines);
    }

    private function report(): ImportReport {
        $export = InventedConsole::export($this->styles());

        return new StyleImport()->report($export, InventedConsole::modes(), PodProposal::from($export));
    }

    private function style(ImportReport $report, string $title): ImportedStyle {
        return array_find($report->styles, static fn (ImportedStyle $style): bool => $style->title === $title)
               ?? self::fail('No style ' . $title);
    }

    /**
     * @return list<array<string, bool|int|string>>
     */
    private function styles(): array {
        return [
            InventedConsole::style('T-DM', 'tdm', 'mines'),
            InventedConsole::style('T-DM-BM', 'tdm'),
            InventedConsole::style('T-DM-12', 'tdm', 'mines', ['playTime' => 12]),
            InventedConsole::style('T-DM-13-BM-H3S', 'tdm', '13min', ['hitstreakOn' => true, 'hitstreakLength' => 3]),
            InventedConsole::style('T-TMA-BM', 'tdm', 'tma'),
            InventedConsole::style('ZAKLADNY-MZ', 'zakladny'),
            InventedConsole::style('SURVIVAL', 'survival-team', columns: ['HitStreakOn' => false, 'HitstreakLength' => 5, 'HitstreakReward' => 15]),
            InventedConsole::style('T-DM-BM-OFF', 'tdm', columns: ['MineOn01' => false, 'MineType01' => 5]),
            InventedConsole::style('OUR CSGO', 'csgo', columns: ['StartTime' => 99, 'GunSensor' => false]),
            // The one style that switches the extra pod on
            InventedConsole::style('FREE PLAY', 'tdm', columns: ['FormatNumber' => 10, 'MineOn02' => true, 'MineType02' => 1]),
            InventedConsole::style('00-T-TURNAJ', 'tdm', columns: ['PlayTime' => 7]),
        ];
    }
}
