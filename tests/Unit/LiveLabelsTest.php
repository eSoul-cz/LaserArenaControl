<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Agent\Live\LiveLabels;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The gate screen draws its texts from the server: a key the script asks for and the server does not give is an empty
 * line on the screen.
 */
final class LiveLabelsTest extends TestCase
{
    #[Test]
    public function every_warning_of_the_screen_has_its_text(): void {
        $labels = LiveLabels::all();

        // The keys `renderWarnings()` in liveRender.ts reads.
        foreach (['interrupted', 'busLost', 'incomplete', 'unscored'] as $key) {
            self::assertNotSame('', $labels[$key] ?? '', $key);
        }
    }
}
