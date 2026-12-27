<?php

declare(strict_types=1);

namespace Tests\Unit\Groups;

use App\Groups\Domain\NameKey;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class NameKeyTest extends TestCase
{
    /**
     * @return iterable<string,array{string,string}>
     */
    public static function provideSamePerson(): iterable {
        yield 'accents' => ['Šárka Řízková', 'sarka rizkova'];
        yield 'capitals' => ['ŽOFIE', 'žofie'];
        yield 'spaces' => ["  Jan \u{00A0}  Novák ", 'Jan Novák'];
        yield 'decomposed input' => ["Adam Kr\u{030C}i\u{0301}z\u{030C}", 'Adam Kříž'];
        yield 'emoji' => ['Bára 🔥', 'Bára'];
        yield 'emoji with joiners and variation' => ["👨‍👩‍👧 Eliška ❤️", 'Eliška'];
        yield 'signs' => ['Anna-Marie.', 'Anna Marie'];
        yield 'invisible hyphen' => ["Hon\u{00AD}za", 'Honza'];
        yield 'letters without decomposition' => ['Łukasz Đorđe', 'lukasz dorde'];
        yield 'fancy letters' => ['𝓗𝓸𝓷𝔃𝓪', 'Honza'];
        yield 'an apostrophe that is a letter' => ["Мар\u{02BC}яна", "Мар'яна"];
        yield 'Hebrew with and without points' => ['דָּוִד', 'דוד'];
        yield 'emoji only, with and without variation' => ['❤️', '❤'];
    }

    #[DataProvider('provideSamePerson')]
    public function test_spellings_of_one_person(string $a, string $b): void {
        self::assertSame(NameKey::of($b), NameKey::of($a));
    }

    /**
     * @return iterable<string,array{string,string}>
     */
    public static function provideTwoPeople(): iterable {
        yield 'a number' => ['Honza', 'Honza 2'];
        yield 'two emoji with a number' => ['🔥 2', '⭐ 2'];
        yield 'Japanese voicing' => ['かな', 'がな'];
        yield 'Thai vowels' => ['กิน', 'กีน'];
        yield 'Hindi vowels' => ['राम', 'रम'];
        yield 'two emoji' => ['🔥', '⭐'];
        yield 'two sign names' => ['???', '!!!'];
        yield 'an emoji and nothing' => ['🔥', ''];
    }

    #[DataProvider('provideTwoPeople')]
    public function test_different_people_stay_different(string $a, string $b): void {
        self::assertNotSame(NameKey::of($a), NameKey::of($b));
    }
}
