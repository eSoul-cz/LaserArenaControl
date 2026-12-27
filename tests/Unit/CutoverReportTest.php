<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Core\App;
use App\Game\Application\Cutover\ArenaModeMapping;
use App\Game\Application\Cutover\CutoverReport;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** What a cutover or a way back writes down: the report and the mode mapping file. */
final class CutoverReportTest extends TestCase
{
    #[Test]
    public function the_saved_report_holds_every_entry_of_a_list_the_console_shortens(): void {
        $report = new CutoverReport();
        $report->items(array_map(static fn (int $i): string => 'game-' . $i, range(1, 200)), 30);
        $translations = App::getInstance()->translations;
        $previous = $translations->getLang();

        $short = $report->render($translations, 'en_US');
        $whole = $report->render($translations, 'en_US', whole: true);
        // The language is the process's: the tests after this one have to find the one they expect
        $translations->setLang($previous);

        self::assertStringContainsString('game-30', $short);
        self::assertStringNotContainsString('game-31', $short);
        self::assertStringContainsString('and 170 more', $short);
        self::assertStringContainsString('game-200', $whole);
        self::assertStringNotContainsString('and 170 more', $whole);
    }

    #[Test]
    public function a_mode_mapping_file_is_replaced_whole(): void {
        $folder = sys_get_temp_dir() . '/lac-mapping-' . uniqid('', true);
        mkdir($folder);
        $file = $folder . '/mode-mapping.json';
        file_put_contents($file, 'the mapping before');
        // Whoever holds the file keeps reading what was there, never a half written one
        link($file, $folder . '/held');
        try {
            ArenaModeMapping::write(['byTitle' => ['TDM' => ['tdm', null]], 'byId' => []], $file);

            self::assertSame('the mapping before', file_get_contents($folder . '/held'));
            self::assertStringContainsString('"TDM"', (string) file_get_contents($file));
            self::assertSame(['held', 'mode-mapping.json'], array_values(array_diff((array) scandir($folder), ['.', '..'])));
        } finally {
            array_map(unlink(...), glob($folder . '/*') ?: []);
            rmdir($folder);
        }
    }
}
