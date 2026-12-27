<?php

declare(strict_types=1);

namespace Tests\Support\HandEdits;

use App\Game\Application\Edit\HandModes;
use Closure;
use Dibi\Row;
use Lsr\Db\DB;
use Lsr\Orm\ModelRepository;
use mysqli;
use mysqli_result;
use Psr\Log\NullLogger;
use Tests\Support\InProcessClient;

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
        $this->rebuildApplication();
    }

    /**
     * The "import from the file again" button of the games list.
     *
     * @param (Closure(string): string)|null $rewrite What the console wrote differently this time
     */
    private function importAgain(string $name, string $fixture, ?Closure $rewrite = null): void {
        $dir = sys_get_temp_dir() . '/lac-hand-edits-' . uniqid('', true);
        mkdir($dir);
        $file = $dir . '/' . $this->row($name)->results_file . '.game';
        $content = (string) file_get_contents(ROOT . 'tests/Golden/games/' . $fixture . '.game');
        file_put_contents($file, $rewrite === null ? $content : $rewrite($content));
        try {
            $response = InProcessClient::send(
                'POST',
                '/api/results/import/' . $this->world()->code($name),
                json_encode(['dir' => $dir], JSON_THROW_ON_ERROR),
            );
            self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        } finally {
            unlink($file);
            rmdir($dir);
        }
        ModelRepository::clearInstances();
        $this->runQueuedTasks();
    }

    /**
     * Another process that holds the games, as an import does: it writes after a while and lets them go.
     *
     * @param string ...$statements What it writes before it lets go
     */
    private function writeWhileHoldingTheGames(string ...$statements): mysqli {
        $other = new mysqli(
            (string) getenv('DB_HOST'),
            (string) getenv('DB_USER'),
            (string) getenv('DB_PASSWORD'),
            (string) getenv('DB_NAME'),
            (int) getenv('DB_PORT'),
        );
        $lock = "CONCAT(DATABASE(), ':unified-game-import')";
        $locked = $other->query('SELECT GET_LOCK(' . $lock . ', 0)');
        self::assertInstanceOf(mysqli_result::class, $locked);
        self::assertSame(['1'], $locked->fetch_row());
        // The first statement answers at once, the others run while the test goes on
        $other->multi_query(implode(';', ['DO 1', 'DO SLEEP(1)', ...$statements, 'DO RELEASE_LOCK(' . $lock . ')']));

        return $other;
    }

    /** The change that just answered waited for the other write: nothing holds the games any more */
    private function assertWaitedForTheOtherWrite(): void {
        self::assertNull(DB::getConnection()->query("SELECT IS_USED_LOCK(CONCAT(DATABASE(), ':unified-game-import'))")->fetchSingle());
    }

    private function finish(mysqli $other): void {
        while ($other->more_results()) {
            $other->next_result();
        }
        self::assertSame('', $other->error);
        $other->close();
        ModelRepository::clearInstances();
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

    /**
     * An older survival in which the bonus the first team's score lacks changes who leads: the second team has points no
     * player has, more than the first one without its bonus and fewer than with it, as the stored places say.
     */
    private function arrangeOldSurvivalOfSwappedPlaces(): void {
        $this->arrange(['game' => self::TEAM_EVO5]);
        $this->post('game', 'changeMode', ['mode' => self::TEAM_SURVIVAL]);
        $game = (int) $this->row('game')->id;
        DB::query(
            'UPDATE [game_teams] [t] SET [score] = IF([color] = 1, [score] - 1000 * (SELECT COUNT(*) FROM [game_players] [p] WHERE [p.team_id] = [t.id]), 33250), [position] = IF([color] = 1, 2, 1) WHERE [t.game_id] = %i',
            $game,
        );
        DB::update('games', ['meta' => null], ['[id] = %i', $game]);
        self::assertSame([1 => 31350, 2 => 33250], self::teamScores($this->state('game')));
        $this->markSent('game');
        $this->runQueuedTasks();
    }
}
