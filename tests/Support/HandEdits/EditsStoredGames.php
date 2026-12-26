<?php

declare(strict_types=1);

namespace Tests\Support\HandEdits;

use App\Core\App;
use App\Game\Application\Edit\HandModes;
use Dibi\Row;
use Lsr\Db\DB;
use Psr\Log\NullLogger;

/**
 * The hand edits with the switch to the unified game tables on: games imported into them, and edited through the same
 * routes as in {@see EditsFinishedGames}.
 */
trait EditsStoredGames
{
    use EditsFinishedGames;

    protected function switched(): bool {
        return true;
    }

    /** The game's row */
    private function row(string $name): Row {
        $row = DB::select('games', '*')->where('[code] = %s', $this->world()->code($name))->fetch(false);
        self::assertNotNull($row);
        return $row;
    }

    /**
     * Gives the arena a mode mapping, which names the base mode of modes by their number.
     *
     * @param array<int,string> $codes Base mode by legacy mode number
     */
    private function mapModes(array $codes): void {
        $file = (string) tempnam(sys_get_temp_dir(), 'lac-mapping');
        file_put_contents($file, json_encode(['byId' => array_map(static fn (string $code): array => [$code, null], $codes)], JSON_THROW_ON_ERROR));
        $this->printFiles[] = $file;
        $this->replace(HandModes::class, new HandModes(new NullLogger(), $file));
        // Only the handlers hold the service
        $container = App::getContainer();
        foreach (['App\CQRS\CommandHandlers\ChangeStoredGameModeCommandHandler', 'App\CQRS\CommandHandlers\RecalculateStoredSkillCommandHandler'] as $type) {
            foreach ($container->findByType($type) as $name) {
                $container->removeService($name);
            }
        }
    }

    /** Teams in order of places: each place holds a team with players before an emptied one, by score */
    private static function assertPlacesFollowScores(array $state): void {
        self::assertTrue(self::rankedByScore($state), 'Players are not placed by their scores');
        $teams = array_values($state['teams']);
        $members = array_count_values(array_filter(array_column($state['players'], 'team'), is_int(...)));
        $order = [];
        foreach ($state['teams'] as $color => $team) {
            $order[$team['position']] = [isset($members[$color]) ? 1 : 0, $team['score']];
        }
        ksort($order);
        $sorted = array_values($order);
        rsort($sorted);
        self::assertCount(count($teams), $order, 'Two teams share a place');
        self::assertSame($sorted, array_values($order), 'Teams are not placed by their scores, emptied ones last');
    }
}
