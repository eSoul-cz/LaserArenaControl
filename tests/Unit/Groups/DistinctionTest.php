<?php

declare(strict_types=1);

namespace Tests\Unit\Groups;

use App\Groups\Domain\Distinction;
use PHPUnit\Framework\TestCase;

class DistinctionTest extends TestCase
{
    public function test_second_of_a_name(): void {
        self::assertSame('Honza 2', Distinction::suggest('Honza', ['Honza']));
    }

    public function test_numbers_taken_in_any_spelling_are_skipped(): void {
        self::assertSame('Honza 4', Distinction::suggest(' Honza ', ['Honza', 'honza 2', 'HONZA  3']));
    }

    public function test_a_numbered_name_does_not_get_a_second_number(): void {
        self::assertSame('Honza 3', Distinction::suggest('Honza 2', ['Honza', 'Honza 2']));
    }

    public function test_fits_the_longest_name(): void {
        $name = str_repeat('ř', 20);

        self::assertSame(str_repeat('ř', 18) . ' 2', Distinction::suggest($name, [$name]));
    }
}
