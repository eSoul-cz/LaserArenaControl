<?php

declare(strict_types=1);

namespace App\Cron;

use App\Agent\AgentStatusReader;
use App\Agent\AgentSystems;
use App\Agent\State\AgentStateStore;
use App\Devices\Device;
use App\Devices\DeviceRegistry;
use App\Devices\DeviceType;
use App\Services\LaserLiga\Outbox\LaserLigaOutbox;
use App\Services\LaserLiga\Outbox\OutboxRepository;
use App\Services\ResultFileImportStateRepository;
use Lsr\Otel\InstrumentationRegistry;
use OpenTelemetry\API\Metrics\GaugeInterface;
use Psr\Clock\ClockInterface;
use RuntimeException;
use Spiral\RoadRunner\Metrics\Metrics;
use Throwable;

/**
 * The state of the arena that is worth an alert, reported as OpenTelemetry gauges every minute: the program on each
 * console PC, result files not imported, the LaserLiga outbox not drained and the TLS certificate running out. Does
 * nothing while the export is off. Attributes are bounded sets only: no codes, names or keys, and no id but the number
 * of the system (an arena has one or two). An arena without the program reports nothing about it.
 */
final readonly class ArenaMetricsJob extends CronJob
{
    private const array IMPORT_STATES = ['queued', 'processing', 'failed'];

    private GaugeInterface $agentConnected;
    private GaugeInterface $agentSilence;
    private GaugeInterface $agentResults;
    private GaugeInterface $agentClockSkew;
    private GaugeInterface $systemActivityAge;
    private GaugeInterface $imports;
    private GaugeInterface $outboxPending;
    private GaugeInterface $outboxFailing;
    private GaugeInterface $outboxAge;
    private GaugeInterface $certificateExpiry;

    public function __construct(
        InstrumentationRegistry                 $instrumentation,
        private DeviceRegistry                  $devices,
        private AgentStatusReader               $agentStatus,
        private AgentStateStore                 $agentState,
        private AgentSystems                    $systems,
        private ClockInterface                  $clock,
        private ResultFileImportStateRepository $importStates,
        private LaserLigaOutbox                 $outbox,
        private OutboxRepository                $outboxRepository,
        Metrics                                 $metrics,
        private string                         $certificate = '',
    ) {
        parent::__construct($metrics);
        $meter = $instrumentation->meter('esoul/laser-arena-control');
        $this->agentConnected = $meter->createGauge(
            'lac.agent.connected',
            '{agent}',
            '1 while the program on the console PC of the system reports within twice the heartbeat, otherwise 0.',
        );
        $this->agentSilence = $meter->createGauge(
            'lac.agent.silence',
            's',
            'How long the program has not been heard from; 0 while connected, not reported if it never was.',
        );
        $this->agentResults = $meter->createGauge(
            'lac.agent.results',
            '{file}',
            'Result files the connected program holds: waiting to be sent, or refused by LAC.',
        );
        $this->agentClockSkew = $meter->createGauge(
            'lac.agent.clock_skew',
            's',
            'How far the clock of the console PC is behind LAC (ahead: negative); 0 within the tolerance.',
        );
        $this->systemActivityAge = $meter->createGauge(
            'lac.system.activity.age',
            's',
            'Since the last game loaded or the last new result file of a system with the program, within a day.',
        );
        $this->imports = $meter->createGauge(
            'lac.import.pending',
            '{file}',
            'Result files changed in the last day that are queued, being imported or failed.',
        );
        $this->outboxPending = $meter->createGauge('lac.outbox.pending', '{record}', 'Records waiting for LaserLiga.');
        $this->outboxFailing = $meter->createGauge(
            'lac.outbox.failing',
            '{record}',
            'Waiting records whose delivery failed at least once.',
        );
        $this->outboxAge = $meter->createGauge(
            'lac.outbox.oldest.age',
            's',
            'How long the oldest waiting record has been waiting; 0 when none waits.',
        );
        $this->certificateExpiry = $meter->createGauge(
            'lac.certificate.expires_in',
            's',
            'Remaining validity of the TLS certificate of the arena; negative once expired.',
        );
    }

    protected function metricLabel(): string {
        return 'arena_metrics';
    }

    protected function execute(): void {
        // One part failing (Redis down, a certificate that cannot be read) does not hide the others
        $failure = null;
        foreach ([$this->agents(...), $this->imports(...), $this->outbox(...), $this->certificate(...)] as $measure) {
            try {
                $measure();
            } catch (Throwable $e) {
                $failure ??= $e;
            }
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    private function agents(): void {
        $devices = $this->devices->list(DeviceType::AGENT);
        if ($devices === []) {
            return;
        }
        $now = $this->clock->now()->getTimestamp();
        // A system, or the result files, failing does not take the other numbers away
        $failure = null;
        $fileAges = [];
        try {
            $fileAges = $this->importStates->newestFileAges();
        } catch (Throwable $e) {
            $failure = $e;
        }
        foreach ($devices as $device) {
            try {
                $this->agent($device, $now, $fileAges);
            } catch (Throwable $e) {
                $failure ??= $e;
            }
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * @param array<string, int> $fileAges Age of the newest result file by system type
     */
    private function agent(Device $device, int $now, array $fileAges): void {
        $systemId = (int) $device->systemId;
        $status = $this->agentStatus->forDevice($device);
        $system = ['lac.system' => $systemId];
        $attributes = $system + ['lac.agent.mode' => $status->drivesConsole() ? 'control' : 'listen'];

        $this->agentConnected->record((int) $status->isOnline(), $attributes);
        if ($status->isOnline()) {
            $this->agentSilence->record(0, $attributes);
            $this->agentClockSkew->record($status->clockSkew() ?? 0, $system);
            $queue = $status->connection?->state['queue'] ?? null;
            if ($queue !== null) {
                $this->agentResults->record($queue['pending'] ?? 0, $system + ['lac.agent.result.state' => 'waiting']);
                $this->agentResults->record($queue['rejected'] ?? 0, $system + ['lac.agent.result.state' => 'refused']);
            }
        } elseif ($status->lastSeenAt !== null) {
            $this->agentSilence->record(max(0, $now - $status->lastSeenAt->getTimestamp()), $attributes);
        }

        // Signs that the arena works which do not need the program: an alert compares them with its silence
        $ages = [];
        $loadAt = $this->agentState->lastLoadAt($systemId);
        if ($loadAt !== null) {
            $ages[] = max(0, $now - $loadAt->getTimestamp());
        }
        $type = $this->systems->find($systemId)?->type;
        if ($type !== null && isset($fileAges[$type])) {
            $ages[] = $fileAges[$type];
        }
        if ($ages !== []) {
            $this->systemActivityAge->record(min($ages), $system);
        }
    }

    private function imports(): void {
        $counts = $this->importStates->countUnfinished();
        foreach (self::IMPORT_STATES as $state) {
            $this->imports->record($counts[$state] ?? 0, ['lac.import.state' => $state]);
        }
    }

    private function outbox(): void {
        if ( ! $this->outbox->isEnabled()) {
            return;
        }
        $status = $this->outboxRepository->status();
        $this->outboxPending->record($status->pending);
        $this->outboxFailing->record($status->failing);
        $this->outboxAge->record($status->oldest === null ? 0 : max(0, time() - $status->oldest->getTimestamp()));
    }

    private function certificate(): void {
        if ($this->certificate === '') {
            return;
        }
        $pem = is_readable($this->certificate) ? file_get_contents($this->certificate) : false;
        // The first certificate of a chain file is the server's own
        $certificate = $pem === false ? false : openssl_x509_parse($pem);
        if ($certificate === false) {
            throw new RuntimeException('The TLS certificate of LAC_TLS_CERT cannot be read.');
        }
        $this->certificateExpiry->record($certificate['validTo_time_t'] - time());
    }
}
