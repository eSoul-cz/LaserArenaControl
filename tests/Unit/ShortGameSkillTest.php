<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\GameModels\Game\Lasermaxx\Player as LaserMaxxPlayer;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Tests\Support\Golden\FixedRegressionStatCalculator;
use Tests\Support\Golden\GoldenFixtures;
use Tests\Support\Golden\GoldenGameModes;
use Tests\Support\Golden\ParserFactory;

/** A game stopped at once is rated too: its skills have to stay in the column that keeps them. */
final class ShortGameSkillTest extends TestCase
{
    private const string FIXTURE = 'evo6-0602022-0009-new-team-play.game';

    #[Test]
    public function hits_of_teammates_in_a_game_of_twenty_seconds_do_not_overflow_the_skill(): void {
        GoldenFixtures::useApplicationContainer();
        $parser = ParserFactory::create('evo6', new GoldenGameModes());
        $parser->setSource(self::FIXTURE, (string) file_get_contents(GoldenFixtures::dir() . self::FIXTURE), 1_700_000_000);
        $game = $parser->parse();
        // The harness' player class only differs in not reading hits from the database.
        $game->playerClass = get_parent_class($game->playerClass) ?: $game->playerClass;
        $id = 0;
        foreach ($game->teams->getAll() as $team) {
            $team->id = ++$id;
        }
        $calculator = new ReflectionProperty(LaserMaxxPlayer::class, 'calculator');
        foreach ($game->players->getAll() as $player) {
            $player->id = ++$id;
            $calculator->setValue($player, new FixedRegressionStatCalculator());
            $player->team?->players->add($player);
            $player->hitsOwn = 10;
        }
        $game->end = (clone $game->start)->modify('+20 seconds');

        $game->calculateSkills();

        foreach ($game->players->getAll() as $player) {
            // skill is a signed smallint
            self::assertGreaterThan(-32_768, $player->skill, $player->name);
        }
    }
}
