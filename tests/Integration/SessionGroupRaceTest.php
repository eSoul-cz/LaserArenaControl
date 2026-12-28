<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\App;
use App\CQRS\CommandHandlers\ImportResultFileCommandHandler;
use App\CQRS\Commands\ImportResultFileCommand;
use App\DataObjects\Import\ResultFileImportStatus;
use App\Services\ResultFileImportStateRepository;
use App\Services\ResultFileVersionFactory;
use DateTimeImmutable;
use Lsr\Db\DB;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\SessionGroupApi;
use Tests\Support\SessionGroupsOn;
use Tests\Support\SessionGroupWorld;

/**
 * A tablet adds a person while a game joins the group: the game waits for the group before it reads anything, so it sees
 * the person and no second one is made. Committed, not in a sandbox: another process writes beside the test.
 */
final class SessionGroupRaceTest extends TestCase
{
    use SessionGroupsOn;
    use SessionGroupApi;

    /** Its players are "Player 01" to "Player 05" */
    private const string PLAYED = ROOT . 'tests/Golden/games/evo5-0504006-0616_archive-3-team-tma.game';

    private string $file;
    private int $lastGame;
    private int $lastGroup;

    #[Before]
    protected function rememberWhatWasThere(): void {
        $this->file = sys_get_temp_dir() . '/lac-race-' . bin2hex(random_bytes(6)) . '.game';
        $this->lastGame = (int) DB::select('games', 'MAX([id])')->fetchSingle(false);
        $this->lastGroup = (int) DB::select('game_groups', 'MAX([id_group])')->fetchSingle(false);
    }

    #[After]
    protected function removeWhatWasMade(): void {
        $db = DB::getConnection();
        $db->query('DELETE FROM [games] WHERE [id] > %i', $this->lastGame);
        foreach (['session_people' => 'group_id', 'roster_members' => 'session_group_id', 'session_group_state' => 'group_id', 'session_groups' => 'id', 'game_groups' => 'id_group'] as $table => $column) {
            $db->query('DELETE FROM %n WHERE %n > %i', $table, $column, $this->lastGroup);
        }
        $db->query('DELETE FROM %n WHERE [path_hash] = %s', ResultFileImportStateRepository::TABLE, sha1($this->file));
        @unlink($this->file);
    }

    #[Test]
    public function a_game_given_to_a_group_from_the_game_list_sees_who_is_added_meanwhile(): void {
        $group = SessionGroupWorld::birthday(games: 0);
        $code = $this->import(null);

        $this->beside($group, 'Player 01', fn () => $this->ok('POST', '/api/games/' . $code . '/group', ['groupId' => $group]));

        self::assertSame(1, $this->peopleNamed($group, 'Player 01'));
    }

    #[Test]
    public function an_imported_game_of_a_group_no_load_recorded_sees_who_is_added_meanwhile(): void {
        $group = SessionGroupWorld::birthday(games: 0);

        $this->beside($group, 'Player 01', fn () => $this->import($group));

        self::assertSame(1, $this->peopleNamed($group, 'Player 01'));
    }

    private function peopleNamed(int $group, string $name): int {
        return count(array_keys(array_column($this->ok('GET', '/groups/' . $group)['persons'], 'name'), $name, true));
    }

    /**
     * Runs the call while another process holds the group and adds a person to it, committing a second later.
     *
     * @param callable(): mixed $call
     */
    private function beside(int $group, string $name, callable $call): void {
        $script = <<<'PHP'
            [, $group, $name] = $argv;
            $db = new mysqli(getenv('DB_HOST'), getenv('DB_USER'), getenv('DB_PASSWORD'), getenv('DB_NAME'), (int) getenv('DB_PORT'));
            $db->begin_transaction();
            $db->query('SELECT `id_group` FROM `game_groups` WHERE `id_group` = ' . (int) $group . ' FOR UPDATE');
            $db->execute_query('INSERT INTO `roster_members` (`session_group_id`, `name`, `source`) VALUES (?, ?, ?)', [$group, $name, 'entered']);
            $db->execute_query('INSERT INTO `session_people` (`member_id`, `group_id`, `free`, `added_by`, `added_at`) VALUES (?, ?, 0, ?, NOW())', [$db->insert_id, $group, 'tablet']);
            echo "held\n";
            usleep(1_000_000);
            $db->commit();
            PHP;
        $process = proc_open([PHP_BINARY, '-r', $script, (string) $group, $name], [1 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        try {
            self::assertSame("held\n", fgets($pipes[1]));
            $call();
        } finally {
            fclose($pipes[1]);
            self::assertSame(0, proc_close($process));
        }
    }

    /**
     * @param int|null $group The group the file names, with no load of LAC behind it
     *
     * @return string The code of the game
     */
    private function import(?int $group): string {
        preg_match('/^TIMING\{[^,]+,[^,]+,[^,]+,\s*(\d+)/m', (string) file_get_contents(self::PLAYED), $match);
        $start = DateTimeImmutable::createFromFormat('YmdHis', $match[1] ?? '') ?: self::fail('No start');
        $meta = json_encode(
            ['hash' => 'x', 'mode' => '3-TEAM-TMA', 'loadTime' => $start->getTimestamp() - 60] + ($group === null ? [] : ['group' => $group]),
            JSON_THROW_ON_ERROR,
        );
        file_put_contents($this->file, (string) preg_replace(
            '/^GROUP\{[^}#]*\}#/m',
            'GROUP{,' . base64_encode((string) gzdeflate((string) gzdeflate($meta))) . '}#',
            (string) file_get_contents(self::PLAYED),
        ));
        $version = new ResultFileVersionFactory()->fromFile($this->file);
        App::getServiceByType(ResultFileImportStateRepository::class)
            ?->saveSeen($version, 'evo5', ResultFileImportStatus::QUEUED, new DateTimeImmutable());
        $result = App::getContainer()->createInstance(ImportResultFileCommandHandler::class)->handle(
            new ImportResultFileCommand(
                path: $version->path,
                pathHash: $version->pathHash,
                system: 'evo5',
                mtime: $version->mtime,
                size: $version->size,
                contentHash: $version->contentHash,
                version: $version->version,
                force: false,
            ),
        );
        self::assertSame(ResultFileImportStatus::IMPORTED, $result->status, $result->error ?? '');

        return (string) DB::select('games', '[code]')->where('[id] > %i', $this->lastGame)->fetchSingle(false);
    }
}
