<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Core\App;
use App\Core\Workers\JobsWorker;
use App\Core\Workers\SavedSettings;
use App\Core\Workers\WorkerPools;
use App\GameModels\Game\Lasermaxx\Evo5\Game;
use App\GameModels\Game\PrintStyle;
use App\GameModels\StaticCache;
use App\Gate\Models\GateScreenModel;
use App\Gate\Screens\GateScreen;
use App\Gate\Screens\ImageScreen;
use App\Gate\Screens\Results\ResultsScreen;
use App\Gate\Settings\ImageScreenType;
use App\Gate\Settings\ImageSettings;
use App\Http\Controllers\Api\Debug;
use App\Http\Controllers\Api\Logs;
use App\Services\GameHighlight\GameHighlightService;
use Lsr\Core\Config;
use Lsr\Core\Controllers\Controller;
use Lsr\Core\Requests\RequestFactory;
use Lsr\ObjectValidation\Exceptions\ValidationException;
use Lsr\Roadrunner\Lifecycle\ServiceResetter;
use Lsr\Roadrunner\Tasks\Serializers\TaskSerializerInterface;
use Lsr\Roadrunner\Tasks\TaskDispatcherInterface;
use Lsr\Roadrunner\Tasks\TaskPayloadInterface;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use ReflectionProperty;
use Spiral\Goridge\RPC\AsyncRPCInterface;
use Spiral\RoadRunner\Jobs\Task\ReceivedTaskInterface;
use Tests\Support\RecordingLogger;
use Tracy\Debugger;

/**
 * A RoadRunner worker lives through many requests and tasks: what one of them leaves in a shared service, a static
 * property or the loaded configuration must not be what the next one gets.
 */
final class WorkerStateTest extends TestCase
{
    #[Test]
    public function what_one_gate_sets_on_a_screen_does_not_reach_another_gate_showing_the_same_screen(): void {
        $first = $this->imageScreen();
        $first->setSettings(new ImageSettings(screenType: ImageScreenType::FULLSCREEN))->setReloadTime(42);

        $second = $this->imageScreen();

        self::assertEquals(new ImageSettings(), $second->getSettings());
        self::assertNotSame(42, new ReflectionProperty($second, 'reloadTime')->getValue($second));
    }

    #[Test]
    public function the_config_file_written_while_a_worker_lives_is_read_by_its_next_request(): void {
        $config = App::getInstance()->config;
        $iniFile = new ReflectionProperty(Config::class, 'iniFile');
        $loaded = new ReflectionProperty(Config::class, 'config');
        $before = [$iniFile->getValue($config), $loaded->getValue($config)];
        $file = (string) tempnam(sys_get_temp_dir(), 'lac-config');
        try {
            $iniFile->setValue($config, $file);
            file_put_contents($file, "[General]\nCACHE_VERSION = 7\n");
            SavedSettings::reload();
            $first = App::getInstance()->getCacheVersion();

            file_put_contents($file, "[General]\nCACHE_VERSION = 8\n");
            SavedSettings::reload();

            self::assertSame($first + 1, App::getInstance()->getCacheVersion());
        } finally {
            $iniFile->setValue($config, $before[0]);
            $loaded->setValue($config, $before[1]);
            @unlink($file);
            // Reading the file again cached the configuration of this test
            @unlink(TMP_DIR . 'config.cache');
        }
    }

    #[Test]
    public function a_log_download_is_a_response_and_leaves_the_worker_running(): void {
        $file = LOG_DIR . 'workerstate-2001-02-03.log';
        file_put_contents($file, "one line\n");
        try {
            $factory = App::getServiceByType(RequestFactory::class);
            assert($factory instanceof RequestFactory);
            $request = $factory->fromPsrRequest(
                new Psr17Factory()->createServerRequest('GET', 'http://localhost/api/logs/download')
                    ->withQueryParams(['log' => 'workerstate', 'date' => '2001-02-03']),
            );
            $controller = new Logs();
            $response = $controller->download($request);

            self::assertSame(200, $response->getStatusCode());
            self::assertSame('attachment; filename="workerstate-2001-02-03.log"', $response->getHeaderLine('Content-Disposition'));
            self::assertSame("one line\n", (string) $response->getBody());
        } finally {
            unlink($file);
        }
    }

    #[Test]
    public function a_task_starts_and_ends_without_what_the_game_models_cached(): void {
        $dispatcher = new class implements TaskDispatcherInterface {
            /** @var list<bool> */
            public array $sawCached = [];

            public static function getDiName(): string {
                return 'test.workerState';
            }

            public function process(ReceivedTaskInterface $task, ?TaskPayloadInterface $payload = null): void {
                $this->sawCached[] = PrintStyle::$gotVars;
                PrintStyle::$gotVars = true;
            }
        };
        $container = App::getContainer();
        $container->removeService('test.workerState');
        $container->addService('test.workerState', $dispatcher);
        $task = $this->createStub(ReceivedTaskInterface::class);
        $task->method('getName')->willReturn('test.workerState');
        $task->method('getPayload')->willReturn('');
        $task->method('isCompleted')->willReturn(true);
        $worker = new JobsWorker($this->createStub(TaskSerializerInterface::class));
        $worker->app = App::getInstance();
        $logger = new RecordingLogger();
        $worker->setLogger($logger);
        Debugger::$logDirectory = LOG_DIR;
        try {
            PrintStyle::$gotVars = true;
            $worker->handleTask($task);

            self::assertSame([false], $dispatcher->sawCached);
            self::assertFalse(PrintStyle::$gotVars);
            self::assertSame([], $logger->records);
        } finally {
            StaticCache::clear();
            $container->removeService('test.workerState');
        }
    }

    #[Test]
    public function the_players_found_for_highlights_are_forgotten_after_each_request_and_task(): void {
        $service = App::getServiceByType(GameHighlightService::class);
        assert($service instanceof GameHighlightService);
        $cache = new ReflectionProperty(GameHighlightService::class, 'playerCache');
        $cache->setValue($service, ['game' => ['name' => null]]);
        $resetter = App::getService('roadrunner.reset.services');
        assert($resetter instanceof ServiceResetter);

        $resetter->reset(new NullLogger());

        self::assertSame([], $cache->getValue($service));
    }

    #[Test]
    public function the_archive_of_all_logs_is_a_download_too(): void {
        $file = LOG_DIR . 'workerstate-2001-02-03.log';
        file_put_contents($file, "one line\n");
        try {
            $factory = App::getServiceByType(RequestFactory::class);
            assert($factory instanceof RequestFactory);
            $request = $factory->fromPsrRequest(
                new Psr17Factory()->createServerRequest('GET', 'http://localhost/api/logs/download'),
            );

            $response = new Logs()->download($request);

            self::assertSame(200, $response->getStatusCode());
            self::assertSame('application/zip', $response->getHeaderLine('Content-Type'));
            self::assertSame('attachment; filename="logs.zip"', $response->getHeaderLine('Content-Disposition'));
            self::assertStringStartsWith('PK', (string) $response->getBody());
        } finally {
            unlink($file);
            @unlink(LOG_DIR . 'logs.zip');
        }
    }

    #[Test]
    public function a_results_screen_shows_each_game_on_a_screen_of_its_own(): void {
        $results = GateScreen::fresh(ResultsScreen::getDiKey());
        assert($results instanceof ResultsScreen);
        $game = new Game();

        self::assertNotSame($results->modeScreen($game), $results->modeScreen($game));
    }

    #[Test]
    public function only_a_screen_is_built_for_a_name_that_came_from_a_request(): void {
        $app = App::getInstance();
        try {
            GateScreen::fresh('app');
            self::fail('The application was built again as a screen.');
        } catch (ValidationException) {
        }

        self::assertSame($app, App::getInstance());
    }

    #[Test]
    public function the_workers_are_replaced_when_the_debug_switch_is_written(): void {
        $file = PRIVATE_DIR . 'config.ini';
        $config = (string) file_get_contents($file);
        $reset = [];
        $rpc = $this->createStub(AsyncRPCInterface::class);
        $rpc->method('call')->willReturn(['http', 'jobs']);
        $rpc->method('callIgnoreResponse')->willReturnCallback(
            static function (string $method, mixed $service) use (&$reset): void {
                $reset[] = [$method, $service];
            },
        );
        $debug = new Debug(new WorkerPools($rpc));
        $factory = App::getServiceByType(RequestFactory::class);
        assert($factory instanceof RequestFactory);
        // Not `init()`: it reads the session
        new ReflectionProperty(Controller::class, 'request')->setValue(
            $debug,
            $factory->fromPsrRequest(new Psr17Factory()->createServerRequest('POST', 'http://localhost/api/debug')),
        );
        try {
            $debug->disable();
            $debug->enable();
        } finally {
            file_put_contents($file, $config);
        }

        $round = [['resetter.Reset', 'http'], ['resetter.Reset', 'jobs']];
        self::assertSame([...$round, ...$round], $reset);
    }

    private function imageScreen(): ImageScreen {
        $model = new GateScreenModel();
        $model->screenSerialized = ImageScreen::getDiKey();
        $screen = $model->getScreen();
        self::assertInstanceOf(ImageScreen::class, $screen);
        return $screen;
    }
}
