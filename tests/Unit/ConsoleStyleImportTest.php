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
use Lsr\LgDomain\Mode\Pod\PodRole;
use Lsr\LgDomain\Mode\Pod\PodSlot;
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
                1 => ['Sal', PodRole::Mine, [0 => 3, 1 => 5]],
                2 => ['Extra', PodRole::Bonus, [0 => 3, 1 => 5]],
                3 => ['Mina nahore', PodRole::BaseTop, [0 => 3, 1 => 5]],
                4 => ['Mina dole', PodRole::BaseBottom, [0 => 3, 1 => 5]],
            ],
            array_map(
                static fn (PodSlot $slot): array => [$slot->name, $slot->role, $slot->types],
                array_filter($layout->slots, static fn (PodSlot $slot): bool => $slot->installed),
            ),
        );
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
                'OUR CSGO'         => [ImportStatus::Differs, 'csgo', null, []],
                'FREE PLAY'        => [ImportStatus::None, null, null, []],
                '00-T-TURNAJ'      => [ImportStatus::Tournament, null, null, []],
            ],
            $found,
        );
        self::assertEquals(
            [new ColumnDifference('StartTime', '99', '40'), new ColumnDifference('GunSensor', '0', '1')],
            $this->style($report, 'OUR CSGO')->differences,
        );
        // The arena's own values of the mode, which only --differences keeps
        self::assertSame(['csgo'], array_keys($report->forks));
        self::assertSame(99, $report->forks['csgo']->settings['startTime']->value);
        self::assertSame(['evo6' => ['GunSensor' => false]], $report->forks['csgo']->advanced);
    }

    #[Test]
    public function the_report_says_in_words_what_differs(): void {
        $report = $this->report();

        $lines = new ImportReportText(InventedConsole::modes())->styles($report);

        self::assertContains('  T-DM-12 => Team deathmatch / S minami (game length 12)', $lines);
        self::assertContains('      Preparation time: the console has 99, LAC writes 40', $lines);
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
            InventedConsole::style('OUR CSGO', 'csgo', columns: ['StartTime' => 99, 'GunSensor' => false]),
            InventedConsole::style('FREE PLAY', 'tdm', columns: ['FormatNumber' => 10]),
            InventedConsole::style('00-T-TURNAJ', 'tdm', columns: ['PlayTime' => 7]),
        ];
    }
}
