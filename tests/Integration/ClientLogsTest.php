<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Telemetry\Telemetry;
use App\Install\RemoveOldCallLogs;
use App\Services\GotenbergService;
use App\Services\GuzzleFactory;
use App\Services\LaserLiga\LigaApi;
use App\Services\Mercure\MercureHub;
use FilesystemIterator;
use GuzzleHttp\Exception\GuzzleException;
use Lsr\Core\App;
use Lsr\Core\Config;
use Lsr\Db\DB;
use Lsr\Orm\ModelRepository;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Redis;
use Spiral\RoadRunner\Metrics\Metrics;
use SplFileInfo;
use Symfony\Component\Serializer\Serializer;
use Tests\Support\LigaStub;

/** The logs of the HTTP clients say what was called and how it ended, not what was sent or received */
final class ClientLogsTest extends TestCase
{
    private const string PASSWORD = 'Marker-Password-q7';
    private const string KEY = 'markerkey4f1c9a7d2e8b';
    private const string EMAIL = 'marker.person@example.invalid';

    #[Test]
    public function no_client_writes_a_password_a_key_or_an_e_mail_into_the_logs(): void {
        $stub = LigaStub::start($this->createStub(Metrics::class));
        $db = DB::getConnection();
        $db->begin();
        $music = sys_get_temp_dir() . '/lac-marker-' . uniqid('', true);
        try {
            $factory = new GuzzleFactory();
            $address = parse_url($stub->api->url);
            $account = ['email' => self::EMAIL, 'password' => self::PASSWORD];
            file_put_contents($music . '.preview.mp3', self::EMAIL);
            $db->delete('music');
            $db->insert('music', ['name' => 'Marker', 'file_name' => $music . '.mp3']);
            ModelRepository::clearInstances();

            foreach ([200, 422] as $status) {
                $stub->repeats($status);

                foreach ([true, false] as $logged) {
                    $client = $factory->makeClient($stub->api->url, self::KEY, $logged);
                    $client->get('players', ['query' => ['search' => self::EMAIL, 'key' => self::KEY]]);
                    $client->post('players', ['json' => $account]);
                    $client->put('players', ['form_params' => $account]);
                }

                $api = new LigaApi(
                    $stub->api->url,
                    self::KEY,
                    $this->createStub(Metrics::class),
                    App::getServiceByType(Serializer::class),
                    $factory,
                );
                $api->get('players', ['search' => self::EMAIL]);
                $api->post('/api/players', $account);
                $api->syncMusicModes();

                $gotenberg = new GotenbergService('http://' . $address['host'], $address['port']);
                $gotenberg->get('/health', ['token' => self::KEY]);
                $gotenberg->post('/forms/chromium/convert/html', [
                    ['name' => 'files', 'contents' => self::EMAIL . ' ' . self::PASSWORD, 'filename' => 'index.html'],
                ]);

                $this->hub($stub->api->url)->publish('games', ['player' => self::EMAIL]);
            }

            // A transfer that fails: the exception must not carry the address whole into another log
            try {
                $factory->makeClient('http://127.0.0.1:9', self::KEY)->get('players', ['query' => ['search' => self::EMAIL]]);
                self::fail('Nothing listens there.');
            } catch (GuzzleException $e) {
                self::assertStringNotContainsString('marker', $e->getMessage());
                Telemetry::logger(LOG_DIR, 'ligaApi')->exception($e);
            }
        } finally {
            $db->rollback();
            ModelRepository::clearInstances();
            $stub->stop();
            @unlink($music . '.preview.mp3');
        }

        $logs = '';
        foreach ($this->files(LOG_DIR) as $file) {
            $content = (string) file_get_contents($file);
            foreach ([self::PASSWORD, self::KEY, self::EMAIL, urlencode(self::EMAIL)] as $marker) {
                self::assertStringNotContainsString($marker, $content, $file);
            }
            $logs .= $content;
        }
        // The calls are there all the same
        self::assertMatchesRegularExpression('~GET http://[^ ]+/api/players\?search=\*\*\*&key=\*\*\* 422 \d+ ms \d+ B Refused: ~', $logs);
        self::assertStringContainsString('Music upload failed: 422 Refused: ', $logs);
        self::assertStringContainsString('Request failed: GET http://127.0.0.1:9/api/players?search=*** (cURL error 7)', $logs);
    }

    #[Test]
    public function the_old_logs_of_the_clients_are_removed_with_their_archives(): void {
        $dir = sys_get_temp_dir() . '/lac-old-logs-' . uniqid('', true) . '/';
        $old = [
            'guzzle-2026-01-01.log', 'ligaApi-2026-01-01.log', 'gotenberg-2026-01-01.log', 'logs.zip',
            'archive/guzzle-2026-01-1.zip', 'services/tournaments-2026-01-01.log', 'db-2026-01-01.log',
        ];
        $kept = ['cron-2026-01-01.log', 'archive/cron-2026-01-1.zip', 'results/import-command-2026-01-01.log'];
        foreach ([...$old, ...$kept] as $file) {
            @mkdir(dirname($dir . $file), recursive: true);
            file_put_contents($dir . $file, 'x');
        }

        self::assertSame([], RemoveOldCallLogs::remove($dir));

        $left = array_map(static fn (string $file) => substr($file, strlen($dir)), $this->files($dir));
        self::assertEqualsCanonicalizing($kept, $left);
        array_map(unlink(...), $this->files($dir));
    }

    private function hub(string $url): MercureHub {
        $config = new class (['MERCURE_URL' => $url, 'MERCURE_PUBLISHER_JWT_KEY' => self::KEY]) extends Config {
            /**
             * @param array<string, string> $env
             */
            public function __construct(private readonly array $env) {
                parent::__construct('/tmp');
            }

            public function getConfig(?string $category = null): array {
                return $category === 'ENV' ? $this->env : ['ENV' => $this->env];
            }
        };

        return new MercureHub($config, $this->createStub(Redis::class), Telemetry::logger(LOG_DIR, 'mercure'));
    }

    /** @return list<string> */
    private function files(string $dir): array {
        $files = [];
        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->isFile()) {
                $files[] = $file->getPathname();
            }
        }

        return $files;
    }
}
