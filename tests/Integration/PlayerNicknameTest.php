<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\App;
use App\CQRS\CommandHandlers\ImportResultFileCommandHandler;
use App\CQRS\Commands\ImportResultFileCommand;
use App\DataObjects\Import\ResultFileImportStatus;
use App\Models\Auth\Player;
use App\Services\LaserLiga\PlayerSynchronizationService;
use App\Services\ResultFileImportStateRepository;
use App\Services\ResultFileVersionFactory;
use DateTimeImmutable;
use Lsr\Db\DB;
use Lsr\Orm\ModelRepository;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Spiral\RoadRunner\Metrics\Metrics;
use Tests\Support\LigaStub;

/**
 * A LaserLiga nickname takes up to 50 characters; the synchronisation of players keeps all of them.
 *
 * Needs the database installed (`bin/console install`) and Redis; run with `composer test:integration`.
 */
final class PlayerNicknameTest extends TestCase
{
    private const string CODE = '1-LONG5';
    /** 50 characters, accents among them */
    private const string NICKNAME = 'Přemysl Otakar Železný Dobrotivý z Kunštátu a Lípy';
    private const string RENAMED = 'Žofie Anežka Kateřina Šťastná z Házmburka a Dubé X';

    private LigaStub $liga;

    protected function setUp(): void {
        $this->liga = LigaStub::start(
            new class extends Metrics {
                public function __construct() {
                }

                public function add(string $name, float $value, array $labels = []): void {
                }

                public function set(string $name, float $value, array $labels = []): void {
                }
            },
        );
    }

    protected function tearDown(): void {
        $this->liga->stop();
        DB::delete(Player::TABLE, ['[code] = %s', self::CODE]);
        ModelRepository::clearInstances();
    }

    #[Test]
    public function the_synchronisation_keeps_a_nickname_of_fifty_characters(): void {
        self::assertSame([50, 50], [mb_strlen(self::NICKNAME), mb_strlen(self::RENAMED)]);
        $this->liga->players([self::player(self::NICKNAME)]);
        $sync = App::getServiceByType(PlayerSynchronizationService::class);
        self::assertNotNull($sync);

        $sync->syncAllArenaPlayers();
        self::assertSame(self::NICKNAME, $this->stored());

        ModelRepository::clearInstances();
        $this->liga->players([self::player(self::RENAMED)]);
        $sync->syncAllLocalPlayers();
        self::assertSame(self::RENAMED, $this->stored());
    }

    /** The load keeps the whole name for the result, also on the legacy game tables. */
    #[Test]
    public function a_result_keeps_a_name_of_fifty_characters(): void {
        $golden = (string) file_get_contents(ROOT . 'tests/Golden/games/evo5-0504006-0616_archive-3-team-tma.game');
        // The console wrote the load's meta data back; the game started a minute after it
        $meta = json_encode(
            [
                'mode'     => '3-TEAM-TMA',
                'loadTime' => new DateTimeImmutable('2018-01-15 16:36:42')->getTimestamp(),
                'hash'     => 'long-name',
                'p2n'      => self::NICKNAME,
            ],
            JSON_THROW_ON_ERROR,
        );
        $file = sys_get_temp_dir() . '/lac-nickname-' . bin2hex(random_bytes(6)) . '.game';
        file_put_contents(
            $file,
            preg_replace('/^GROUP\{[^}#]*\}#/m', 'GROUP{,' . base64_encode((string) gzdeflate((string) gzdeflate($meta))) . '}#', $golden),
        );

        $games = (int) DB::select('evo5_games', 'MAX([id_game])')->fetchSingle(false);
        try {
            $version = new ResultFileVersionFactory()->fromFile($file);
            App::getContainer()->getByType(ResultFileImportStateRepository::class)
                ->saveSeen($version, 'evo5', ResultFileImportStatus::QUEUED, new DateTimeImmutable());
            $result = App::getContainer()->createInstance(ImportResultFileCommandHandler::class)->handle(
                new ImportResultFileCommand(
                    path: $version->path,
                    pathHash: $version->pathHash,
                    system: 'evo5',
                    mtime: $version->mtime,
                    size: $version->size,
                    contentHash: $version->contentHash,
                    version: $version->version,
                    force: true,
                ),
            );

            self::assertSame(ResultFileImportStatus::IMPORTED, $result->status, (string) $result->error);
            self::assertSame(
                self::NICKNAME,
                DB::select('evo5_players', '[name]')->where('[vest] = 2')->orderBy('[id_player]')->desc()->fetchSingle(false),
            );
        } finally {
            unlink($file);
            // A game left on the legacy tables would keep the later tests off the unified ones
            DB::delete('evo5_games', ['[id_game] > %i', $games]);
        }
    }

    private function stored(): mixed {
        return DB::select(Player::TABLE, '[nickname]')->where('[code] = %s', self::CODE)->fetchSingle(false);
    }

    /** @return array<string,mixed> A player as LaserLiga lists them */
    private static function player(string $nickname): array {
        return [
            'id'          => 1,
            'nickname'    => $nickname,
            'code'        => self::CODE,
            'arena'       => 1,
            'email'       => 'long@example.test',
            'birthday'    => null,
            'stats'       => ['rank' => 250, 'gamesPlayed' => 1, 'arenasPlayed' => 1],
            'connections' => [],
        ];
    }
}
