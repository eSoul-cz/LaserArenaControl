<?php

declare(strict_types=1);

namespace Tests\Unit\Groups;

use App\Groups\Domain\SimilarNames;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SimilarNamesTest extends TestCase
{
    /**
     * @return iterable<array{string,string}>
     */
    public static function provideSimilar(): iterable {
        yield 'a letter more' => ['Ondra', 'Ondraa'];
        yield 'a letter less' => ['Filip', 'Filp'];
        yield 'another letter' => ['Bára', 'Barča'];
        yield 'one letter changed' => ['Lucka', 'Lucko'];
        yield 'two letters swapped' => ['Jakub', 'Jakbu'];
        yield 'short form' => ['Ondra', 'Ondrášek'];
        yield 'three letter beginning' => ['Tom', 'Tomáš'];
        yield 'nickname as a beginning' => ['Maty', 'Matyáš'];
        yield 'with a surname' => ['Terka', 'Terka Malá'];
        yield 'with and without an initial' => ['Anna', 'Anna K'];
        // The price of the rule: two people, one a beginning of the other. A quiet sign, nothing is blocked.
        yield 'brother and sister' => ['Jan', 'Jana'];
    }

    /**
     * @return iterable<array{string,string}>
     */
    public static function provideNotSimilar(): iterable {
        yield 'the same person' => ['Adéla', 'adela'];
        yield 'numbered on purpose' => ['Honza', 'Honza 2'];
        yield 'two numbered' => ['Honza 2', 'Honza 3'];
        yield 'two changes, one of them looking like a swap' => ['Dana', 'Dxaa'];
        yield 'two initials' => ['Anna K', 'Anna M.'];
        yield 'short names a letter apart' => ['Ema', 'Eva'];
        yield 'two letter beginning' => ['Al', 'Aleš'];
        yield 'two letters apart' => ['Anička', 'Anča'];
        yield 'two letters apart too' => ['Vojta', 'Vojtěch'];
        yield 'another nickname of one name' => ['Jan', 'Honza'];
        yield 'different people' => ['Petr', 'Pavel'];
        yield 'two emoji' => ['🔥', '⭐'];
    }

    #[DataProvider('provideSimilar')]
    public function test_similar(string $a, string $b): void {
        self::assertTrue(SimilarNames::similar($a, $b));
        self::assertTrue(SimilarNames::similar($b, $a));
    }

    #[DataProvider('provideNotSimilar')]
    public function test_not_similar(string $a, string $b): void {
        self::assertFalse(SimilarNames::similar($a, $b));
        self::assertFalse(SimilarNames::similar($b, $a));
    }

    public function test_among_a_group(): void {
        $names = [5 => 'Ondra', 6 => 'Ondrášek', 7 => 'Kuba', 8 => 'Kubaa', 9 => 'Petr'];

        self::assertSame([5 => [6], 6 => [5], 7 => [8], 8 => [7]], SimilarNames::among($names));
    }

    public function test_a_pair_marked_as_two_people_is_not_similar_any_more(): void {
        $names = [1 => 'Jan', 2 => 'Jana', 3 => 'Janek'];

        self::assertSame([1 => [3], 3 => [1]], SimilarNames::among($names, [[2, 1]]));
    }
}
