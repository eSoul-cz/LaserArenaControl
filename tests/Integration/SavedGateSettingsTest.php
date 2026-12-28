<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\App;
use App\Gate\Models\GateScreenModel;
use App\Gate\Models\GateType;
use App\Gate\Screens\Results\ResultsScreen;
use App\Gate\Settings\HiddenResultsStyle;
use App\Gate\Settings\ResultsSettings;
use Lsr\Caching\Cache;
use Lsr\Db\DB;
use Lsr\Orm\ModelRepository;
use Nette\Caching\Storage;
use PHPUnit\Framework\TestCase;
use Tests\Support\DisposableDatabase;
use Tests\Support\DrivesHttpWorker;
use Tests\Support\RecordingLogger;
use Tracy\Debugger;

/**
 * Settings of a gate saved while the gate is being shown are kept and used from the next request on, whichever worker
 * serves it.
 *
 * Needs the database (`bin/console install`) and Redis; run with `composer test:integration`.
 */
class SavedGateSettingsTest extends TestCase
{
    use DisposableDatabase;
    use DrivesHttpWorker;

    private const string SLUG = 'saved-gate-settings';

    private int $outputBuffers;

    private GateType $gate;

    private Cache $original;

    protected function setUp(): void {
        $this->outputBuffers = ob_get_level();
        $this->requireDisposableDatabase();
        Debugger::$logDirectory = LOG_DIR;
        // The application's cache, which the tests replace with one that keeps nothing: the workers share it.
        $original = App::getService('cache');
        assert($original instanceof Cache);
        $this->original = $original;
        $storage = App::getService('cache.storage');
        assert($storage instanceof Storage);
        $this->useCache(new Cache($storage, 'saved-gate-settings', false));
        $screen = App::getService('gate.screens.results');
        self::assertInstanceOf(ResultsScreen::class, $screen);
        $this->gate = new GateType();
        $this->gate->setName('Saved gate settings')->setSlug(self::SLUG);
        $this->gate->addScreen($screen, new ResultsSettings(120));
        self::assertTrue($this->gate->save());
    }

    protected function tearDown(): void {
        // A RoadRunner worker captures the output while it runs; give it back to PHPUnit.
        while (ob_get_level() > $this->outputBuffers) {
            ob_end_clean();
        }
        if (isset($this->gate->id)) {
            DB::delete(GateScreenModel::TABLE, ['id_gate = %i', $this->gate->id]);
            DB::delete(GateType::TABLE, ['id_gate = %i', $this->gate->id]);
            $this->gate->clearCache();
        }
        ModelRepository::clearInstances();
        $this->useCache($this->original);
    }

    public function test_settings_saved_while_the_gate_is_shown_are_used_at_once(): void {
        $responses = [];
        $logger = new RecordingLogger();
        $shows = $this->httpWorker($responses, $logger);
        // The other worker of the pool, with a memory of its own.
        $saves = App::getContainer()->createService('roadrunner.worker.http');
        self::assertNotSame($shows, $saves);
        $this->connectWorker($saves, $responses, $logger);

        $shows->handleRequest($this->workerRequest('GET', '/gate/' . self::SLUG));
        self::assertSame(200, $responses[0]->getStatusCode(), (string) $responses[0]->getBody());

        $screen = array_first($this->gate->screens->models);
        self::assertInstanceOf(GateScreenModel::class, $screen);
        $saves->handleRequest($this->workerRequest('POST', '/settings/gate', [
            'gate' => [
                (string) $this->gate->id => [
                    'name'   => 'Saved gate settings',
                    'slug'   => self::SLUG,
                    'screen' => [
                        (string) $screen->id => [
                            'type'     => ResultsScreen::getDiKey(),
                            'trigger'  => 'default',
                            'order'    => 0,
                            'settings' => ['time' => 121, 'hidden-style' => 'podium'],
                        ],
                    ],
                ],
            ],
        ]));
        self::assertSame(200, $responses[1]->getStatusCode(), (string) $responses[1]->getBody());

        $this->assertStored($screen->id);
        // What the next request of the showing worker reads
        ModelRepository::clearInstances();
        $gate = GateType::getBySlug(self::SLUG);
        self::assertNotNull($gate);
        $settings = array_first($gate->screens->models)?->getSettings();
        self::assertInstanceOf(ResultsSettings::class, $settings);
        self::assertSame(121, $settings->time);
        self::assertSame(HiddenResultsStyle::PODIUM, $settings->hiddenStyle);
    }

    private function useCache(Cache $cache): void {
        $container = App::getContainer();
        $container->removeService('cache');
        $container->addService('cache', $cache);
    }

    private function assertStored(?int $screenId): void {
        $stored = DB::query('SELECT [settings_serialized] FROM %n WHERE [id_screen] = %i', GateScreenModel::TABLE, $screenId)
            ->fetchSingle();
        self::assertIsString($stored);
        $settings = igbinary_unserialize((string) base64_decode($stored, true));
        self::assertInstanceOf(ResultsSettings::class, $settings);
        self::assertSame(121, $settings->time, 'The saved time is lost.');
        self::assertSame(HiddenResultsStyle::PODIUM, $settings->hiddenStyle, 'The saved screen is lost.');
    }
}
