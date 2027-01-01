<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Agent\AgentStatusReader;
use App\Agent\AgentSystems;
use App\Agent\State\AgentConnection;
use App\Cron\ArenaMetricsJob;
use App\Devices\Device;
use App\Devices\DeviceRegistry;
use App\Devices\DeviceType;
use App\Models\System;
use App\Models\SystemType;
use App\Services\ResultFileImportStateRepository;
use DateTimeImmutable;
use Lsr\Core\App;
use Lsr\Db\DB;
use Lsr\Otel\InstrumentationRegistry;
use Lsr\Scheduler\SchedulerJobContext;
use OpenTelemetry\SDK\Logs\NoopLoggerProvider;
use OpenTelemetry\SDK\Metrics\MeterProvider;
use OpenTelemetry\SDK\Metrics\MetricExporter\InMemoryExporter;
use OpenTelemetry\SDK\Metrics\MetricReader\ExportingReader;
use OpenTelemetry\SDK\Trace\TracerProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Spiral\RoadRunner\Metrics\Metrics;
use Symfony\Component\Clock\MockClock;
use Tests\Support\Agent\InMemoryAgentStateStore;

/**
 * The gauges of the arena's state. Needs the database installed (`bin/console install`) and Redis; run with
 * `composer test:integration`. Everything runs in a rolled-back transaction.
 */
final class ArenaMetricsJobTest extends TestCase
{
    private InMemoryExporter $exported;
    private MeterProvider $meters;
    private InMemoryAgentStateStore $state;
    private MockClock $clock;

    protected function setUp(): void {
        DB::getConnection()->begin();
        foreach (['devices', 'result_file_imports', 'liga_outbox'] as $table) {
            DB::delete($table, ['1 = 1']);
        }
        $this->state = new InMemoryAgentStateStore();
        $this->clock = new MockClock();
        $this->exported = new InMemoryExporter();
        $this->meters = MeterProvider::builder()->addReader(new ExportingReader($this->exported))->build();
    }

    protected function tearDown(): void {
        DB::getConnection()->rollback();
        System::clearQueryCache();
    }

    #[Test]
    public function reports_offline_agents_unfinished_imports_and_the_certificate(): void {
        App::getServiceByType(DeviceRegistry::class)?->register(DeviceType::AGENT, 'Test agent', 1);
        $now = date('Y-m-d H:i:s');
        foreach (['queued', 'failed', 'failed', 'imported'] as $index => $status) {
            $this->importState($index, $status, $now);
        }
        // Given up long ago: not part of a backlog
        $this->importState(9, 'failed', '2026-01-01 10:00:00');
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $request = openssl_csr_new(['commonName' => 'arena.test'], $key);
        openssl_x509_export(openssl_csr_sign($request, null, $key, 30), $pem);
        $file = (string) tempnam(sys_get_temp_dir(), 'cert');
        file_put_contents($file, $pem);

        try {
            $this->job($file)->run($this->context());
        } finally {
            unlink($file);
        }

        $values = $this->values();
        self::assertSame(
            [1, 0, 2],
            [
                $values['lac.import.pending queued'],
                $values['lac.import.pending processing'],
                $values['lac.import.pending failed'],
            ],
        );
        self::assertEqualsWithDelta(30 * 86400, $values['lac.certificate.expires_in'], 120);
        // The outbox is off
        self::assertArrayNotHasKey('lac.outbox.pending', $values);
    }

    #[Test]
    public function a_connected_program_reports_what_it_holds_and_its_clock(): void {
        $device = $this->register();
        App::getServiceByType(DeviceRegistry::class)?->setConsoleControl(1, true);
        // Its clock is 20 s behind
        $this->connect($device, silentFor: 10, clockBehind: 20, queue: ['pending' => 2, 'rejected' => 1]);

        self::assertSame(
            [
                'lac.agent.clock_skew 1'      => 20,
                'lac.agent.connected 1 control' => 1,
                'lac.agent.results 1 refused' => 1,
                'lac.agent.results 1 waiting' => 2,
                'lac.agent.silence 1 control' => 0,
            ],
            $this->agentValues(),
        );
    }

    /**
     * What the alert reads ({@see docs/console-program.md}): how long the program is silent, and how long since the arena
     * last showed that it works without it.
     *
     * @return iterable<string, array{int, int|null, int|null, int}> Silent for, last load and last new result file
     *                                                              (seconds ago), activity age expected
     */
    public static function silentPrograms(): iterable {
        // Back within minutes: under the alert's ten minutes
        yield 'a short drop' => [180, null, 60, 60];
        // Gone while games go on: activity newer than the silence
        yield 'a long drop, a load since' => [1200, 300, 5000, 300];
        yield 'a long drop, a result file since' => [1200, null, 400, 400];
        // Switched off after the last game: everything the arena did is older than the silence
        yield 'a closed arena' => [36000, 37000, 36600, 36600];
    }

    #[Test]
    #[DataProvider('silentPrograms')]
    public function a_silent_program_reports_its_silence_and_the_last_activity(
        int  $silentFor,
        ?int $loadAgo,
        ?int $fileAgo,
        int  $activityAge,
    ): void {
        $this->connect($this->register(), $silentFor, queue: ['pending' => 3]);
        if ($loadAgo !== null) {
            $this->state->recordLoad(1, $this->clock->now()->modify('-' . $loadAgo . ' seconds'));
        }
        if ($fileAgo !== null) {
            $this->newResultFile($fileAgo);
        }

        $values = $this->agentValues();

        // The file's age is the database's clock, a second may pass between the insert and the query
        self::assertEqualsWithDelta($activityAge, $values['lac.system.activity.age 1'] ?? null, 2);
        unset($values['lac.system.activity.age 1']);
        // What it held when it was last heard from is not reported as current
        self::assertSame(
            ['lac.agent.connected 1 listen' => 0, 'lac.agent.silence 1 listen' => $silentFor],
            $values,
        );
    }

    #[Test]
    public function an_arena_without_the_program_reports_nothing_about_it(): void {
        $this->state->recordLoad(1, $this->clock->now());
        $this->newResultFile(60);

        self::assertSame([], $this->agentValues());
    }

    #[Test]
    public function a_system_that_cannot_be_read_does_not_take_the_others_with_it(): void {
        $second = new System();
        $second->name = 'Second system';
        $second->type = SystemType::EVO5;
        self::assertTrue($second->save());
        $secondId = (int) $second->id;
        $broken = $this->register();
        $this->connect($this->register($secondId), silentFor: 10);
        $this->state->failing = $broken->id;

        $values = $this->agentValues();

        self::assertSame(1, $values['lac.agent.connected ' . $secondId . ' listen'] ?? null);
        self::assertSame(0, $values['lac.agent.silence ' . $secondId . ' listen'] ?? null);
    }

    private function register(int $system = 1): Device {
        $registry = App::getServiceByType(DeviceRegistry::class);
        self::assertNotNull($registry);
        return $registry->register(DeviceType::AGENT, 'Test agent ' . $system, $system)->device;
    }

    /**
     * @param array{pending?: int, rejected?: int} $queue
     */
    private function connect(Device $device, int $silentFor, int $clockBehind = 0, array $queue = []): void {
        $seen = $this->clock->now()->modify('-' . $silentFor . ' seconds');
        $this->state->saveConnection($device->id, new AgentConnection(
            'session',
            'lac-agent',
            'CONSOLE-PC',
            'run',
            'evo6',
            [],
            $seen,
            $seen,
            ['at' => $seen->modify('-' . $clockBehind . ' seconds')->format(DATE_ATOM), 'console' => 'STANDBY', 'queue' => $queue],
            $seen,
        ));
    }

    private function newResultFile(int $ago): void {
        $type = App::getServiceByType(AgentSystems::class)?->find(1)?->type;
        self::assertNotNull($type);
        DB::query(
            'INSERT INTO %n ([path], [path_hash], [system], [status], [created_at], [updated_at])
             VALUES (%s, %s, %s, %s, NOW() - INTERVAL %i SECOND, NOW())',
            ResultFileImportStateRepository::TABLE,
            '/results/new.game',
            sha1('new'),
            $type,
            'imported',
            $ago,
        );
    }

    /**
     * @return array<string, int|float> What the job reports about programs and the activity of their systems
     */
    private function agentValues(): array {
        $this->job('')->run($this->context());
        $values = array_filter(
            $this->values(),
            static fn (string $name): bool => str_starts_with($name, 'lac.agent.') || str_starts_with($name, 'lac.system.'),
            ARRAY_FILTER_USE_KEY,
        );
        ksort($values);

        return $values;
    }

    private function importState(int $index, string $status, string $updated): void {
        DB::insert(ResultFileImportStateRepository::TABLE, [
            'path'       => '/results/' . $index . '.game',
            'path_hash'  => sha1((string) $index),
            'system'     => 'evo5',
            'status'     => $status,
            'created_at' => $updated,
            'updated_at' => $updated,
        ]);
    }

    private function job(string $certificate): ArenaMetricsJob {
        $container = App::getContainer();

        return $container->createInstance(ArenaMetricsJob::class, [
            'instrumentation' => new InstrumentationRegistry(new TracerProvider(), $this->meters, new NoopLoggerProvider()),
            'metrics'         => $this->createStub(Metrics::class),
            'certificate'     => $certificate,
            'agentState'      => $this->state,
            'agentStatus'     => new AgentStatusReader(
                $container->getByType(DeviceRegistry::class),
                $this->state,
                $this->clock,
            ),
            'clock'           => $this->clock,
        ]);
    }

    private function context(): SchedulerJobContext {
        return new SchedulerJobContext('arenaMetrics', new DateTimeImmutable(), null);
    }

    /** @return array<string, int|float> The last value of each gauge, with the values of its attributes */
    private function values(): array {
        $this->meters->forceFlush();
        $values = [];
        foreach ($this->exported->collect() as $metric) {
            foreach ($metric->data->dataPoints as $point) {
                $values[implode(' ', [$metric->name, ...array_values($point->attributes->toArray())])] = $point->value;
            }
        }

        return $values;
    }
}
