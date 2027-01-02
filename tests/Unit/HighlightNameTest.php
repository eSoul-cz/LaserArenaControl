<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Core\App;
use App\DataObjects\Highlights\GameHighlightType;
use App\DataObjects\Highlights\HighlightDto;
use App\DataObjects\Highlights\HighlightPlayer;
use App\DataObjects\Highlights\TrophyHighlight;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** A highlight shows a name as it is written, also in a Czech sentence that would ask for another case */
final class HighlightNameTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function trophies(): iterable {
        yield 'the player aimed at' => ['favouriteTarget'];
        yield 'the player followed by' => ['favouriteTargetOf'];
    }

    #[DataProvider('trophies')]
    #[Test]
    public function a_name_is_not_declined(string $trophy): void {
        $translations = App::getInstance()->translations;
        $before = $translations->getLang();
        try {
            $translations->setLang('cs_CZ');
            $other = new HighlightPlayer(2, 'Petra');
            $highlight = new TrophyHighlight($trophy, new HighlightPlayer(1, 'Honza', $other, $other));
            $stored = new HighlightDto(
                'game',
                new DateTimeImmutable(),
                0,
                GameHighlightType::TROPHY,
                $highlight->getDescription(),
            );

            // What templates/gate/widgets/highlights.latte prints
            preg_match_all('~<strong[^>]*>([^<]*)</strong>~', $stored->getFormattedDescription(), $matches);

            self::assertSame(['Honza', 'Petra'], $matches[1]);
        } finally {
            $translations->setLang($before);
        }
    }
}
