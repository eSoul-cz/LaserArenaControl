<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Competition\Models\League;
use App\Core\App;
use App\Core\Info;
use App\GameModels\Game\GameModes\AbstractMode;
use App\Gate\Widgets\MusicCount;
use App\Http\Controllers\Api\Gates;
use Lsr\Caching\Cache;
use Lsr\Db\DB;
use Lsr\Interfaces\RequestInterface;
use Lsr\Orm\ModelRepository;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use ReflectionProperty;
use Tests\Support\DisposableDatabase;
use Tests\Support\DrivesHttpWorker;
use Tests\Support\RecordingLogger;

/**
 * What a RoadRunner worker kept of one request and gave to the next one.
 *
 * Needs an installed database made for tests and Redis; run with `composer test:integration`.
 */
final class WorkerStateDatabaseTest extends TestCase
{
    use DisposableDatabase;
    use DrivesHttpWorker;

    #[Test]
    public function an_error_page_is_in_the_language_of_its_own_request(): void {
        $this->requireDisposableDatabase();
        // The worker takes what is printed into a buffer of its own
        $level = ob_get_level();
        $responses = [];
        $worker = $this->httpWorker($responses, new RecordingLogger());
        try {
            $worker->handleRequest($this->page('GET', '/settings', 'en_US'));
            $worker->handleRequest($this->page('GET', '/nothing-here', 'cs_CZ'));
            $worker->handleRequest($this->page('GET', '/settings', 'en_US'));
            $worker->handleRequest($this->page('DELETE', '/list', 'cs_CZ'));
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
            App::getInstance()->translations->setLang('cs_CZ');
        }

        self::assertSame(
            [[200, 'en'], [404, 'cs'], [200, 'en'], [405, 'cs']],
            array_map(
                static function (ResponseInterface $response): array {
                    preg_match('/<html lang="([a-z]+)/', (string) $response->getBody(), $lang);
                    return [$response->getStatusCode(), $lang[1] ?? null];
                },
                $responses,
            ),
        );
    }

    #[Test]
    public function a_league_deleted_after_it_was_looked_up_is_not_found_again(): void {
        $this->requireDisposableDatabase();
        $league = new League();
        $league->name = 'Worker state';
        $league->idPublic = 987_654;
        self::assertTrue($league->save());
        try {
            self::assertNotNull(League::getByPublicId(987_654));
            self::assertTrue($league->delete());
            // What a worker drops between two requests
            ModelRepository::clearInstances();

            self::assertNull(League::getByPublicId(987_654));
        } finally {
            $league->delete();
        }
    }

    #[Test]
    public function the_gates_are_asked_at_the_addresses_saved_now(): void {
        $this->requireDisposableDatabase();
        $saved = Info::get('gates_ips', []);
        Info::set('gates_ips', []);
        // The shared controller of a worker, built while no address was saved; the router answers with a copy of it
        $gates = new Gates();
        try {
            Info::set('gates_ips', ['127.0.0.1']);
            $copy = clone $gates;
            $copy->init($this->workerRequest('POST', '/api/gates/start'));
            // Nothing answers as a gate at this address, and the socket says so with a warning too
            set_error_handler(static fn (): bool => true);
            try {
                $response = $copy->start();
            } finally {
                restore_error_handler();
            }
        } finally {
            Info::set('gates_ips', $saved);
        }

        self::assertSame(500, $response->getStatusCode(), 'No gate was asked.');
    }

    #[Test]
    public function a_widget_counts_the_modes_that_are_rankable_now(): void {
        $this->requireDisposableDatabase();
        $widget = App::getServiceByType(MusicCount::class);
        assert($widget instanceof MusicCount);
        $rankable = new ReflectionProperty(MusicCount::class, 'rankableModeIds');
        $before = $rankable->getValue($widget);
        self::assertNotEmpty($before);
        $mode = (int) array_first($before);
        DB::update(AbstractMode::TABLE, ['rankable' => false], ['id_mode = %i', $mode]);
        try {
            $cache = App::getService('cache');
            assert($cache instanceof Cache);
            $cache->clean([Cache::Tags => [AbstractMode::TABLE]]);

            self::assertNotContains($mode, $rankable->getValue($widget));
        } finally {
            DB::update(AbstractMode::TABLE, ['rankable' => true], ['id_mode = %i', $mode]);
        }
    }

    private function page(string $method, string $path, string $language): RequestInterface {
        return $this->workerRequest($method, $path)
            ->withHeader('Accept', 'text/html')
            ->withCookieParams(['lang' => $language]);
    }
}
