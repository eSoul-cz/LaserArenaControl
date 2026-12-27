<?php

declare(strict_types=1);

namespace Tests\Unit\Game;

use App\Game\Application\Edit\HandResults;
use DateTimeImmutable;
use Lsr\LgDomain\Game\Game;
use Lsr\LgDomain\Game\System;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class HandResultsTest extends TestCase
{
    /**
     * The fingerprint of a moved game reads the stored JSON: the same results entered in another order may not look
     * like a change that a repeated move would overwrite.
     */
    #[Test]
    public function the_same_results_are_stored_the_same_way_in_whatever_order_they_were_entered(): void {
        $first = new Game(System::Evo5, 'code', new DateTimeImmutable('2024-01-01'));
        HandResults::setMatch($first, [2 => ['score' => 5, 'points' => 1], 1 => ['score' => 3, 'points' => 0]]);
        $second = new Game(System::Evo5, 'code', new DateTimeImmutable('2024-01-01'));
        HandResults::setMatch($second, [1 => ['points' => 0, 'score' => 3], 2 => ['points' => 1, 'score' => 5]]);

        self::assertSame(json_encode($first->meta), json_encode($second->meta));
    }
}
