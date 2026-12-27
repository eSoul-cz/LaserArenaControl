<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Gate\Settings\HiddenResultsStyle;
use App\Gate\Settings\ResultsSettings;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ResultsSettingsTest extends TestCase
{
    #[Test]
    public function settings_saved_before_the_hidden_screens_get_the_animation_with_the_message_after_30_seconds(): void {
        $class = ResultsSettings::class;
        $settings = unserialize('O:' . strlen($class) . ':"' . $class . '":1:{s:4:"time";i:90;}');

        self::assertInstanceOf(ResultsSettings::class, $settings);
        self::assertSame(90, $settings->getTime());
        self::assertSame(HiddenResultsStyle::REVEAL, $settings->hiddenStyle);
        self::assertSame(30, $settings->messageAfter);
    }

    #[Test]
    public function untouched_settings_are_stored_as_before_so_the_older_version_still_reads_them(): void {
        $class = ResultsSettings::class;
        $before = 'O:' . strlen($class) . ':"' . $class . '":1:{s:4:"time";i:90;}';

        self::assertSame($before, serialize(unserialize($before)));
    }
}
