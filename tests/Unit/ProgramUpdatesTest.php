<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Agent\AgentStatusReader;
use App\Agent\AgentSystem;
use App\Agent\Commands\AgentCommandType;
use App\Agent\Live\LiveEventIntake;
use App\Agent\Protocol\AgentMessageHandler;
use App\Agent\Update\AgentReleases;
use App\Agent\Update\ProgramUpdate;
use App\Agent\Update\ProgramUpdates;
use App\Agent\Update\ProgramUpdateView;
use App\Devices\Device;
use App\Devices\DeviceRegistry;
use App\Devices\DeviceType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Tests\Support\Agent\FixedAgentSystems;
use Tests\Support\Agent\InMemoryAgentCommandQueue;
use Tests\Support\Agent\InMemoryAgentStateStore;
use Tests\Support\Agent\InMemoryDeviceStore;
use Tests\Support\Agent\InMemoryLiveStateStore;
use Tests\Support\Agent\ReleaseFolder;
use Tests\Support\InProcessLiveEventPublisher;

/**
 * A console PC's program on its way to the version that belongs to LAC: what the program says goes through LAC's message
 * handler, what LAC asks of it is read from the command queue and from what it offers.
 */
final class ProgramUpdatesTest extends TestCase
{
    private const int SYSTEM = 3;
    private const int OTHER_SYSTEM = 4;
    private const int HEARTBEAT = 15;

    private InMemoryAgentStateStore $store;
    private InMemoryAgentCommandQueue $queue;
    private MockClock $clock;
    private ReleaseFolder $folder;
    private DeviceRegistry $registry;
    private Device $device;
    private Device $other;
    private AgentMessageHandler $handler;
    private ProgramUpdates $updates;
    /** @var array<int, array{console: string, queue: int, bus: string}> What each program's heartbeat says */
    private array $consoles = [];

    protected function setUp(): void {
        $this->store = new InMemoryAgentStateStore();
        $this->queue = new InMemoryAgentCommandQueue();
        $this->clock = new MockClock('2027-01-02 10:00:00');
        $this->folder = ReleaseFolder::temporary();
        foreach (['1.0.0', '1.1.0'] as $version) {
            $this->folder->add($version, 'MZ ' . $version)->add($version, 'MZ ' . $version . ' 64 bit', 'amd64');
        }
        $this->registry = new DeviceRegistry(new InMemoryDeviceStore(), $this->clock);
        $this->device = $this->registry->register(DeviceType::AGENT, 'Sál', self::SYSTEM)->device;
        $this->other = $this->registry->register(DeviceType::AGENT, 'Druhý sál', self::OTHER_SYSTEM)->device;
        $this->lac('1.1.0');
    }

    protected function tearDown(): void {
        $this->folder->remove();
    }

    /** LAC of this version, installed (or installed anew) over the same Redis. */
    private function lac(?string $version): void {
        $releases = new AgentReleases($this->folder->dir, $this->folder->pin($version));
        $locks = new LockFactory(new InMemoryStore());
        $this->updates = new ProgramUpdates($releases, $this->store, $this->queue, $locks, $this->clock, self::HEARTBEAT);
        $this->handler = new AgentMessageHandler(
            $this->store,
            new FixedAgentSystems([
                self::SYSTEM       => new AgentSystem(self::SYSTEM, 'Sál', 'evo6', ''),
                self::OTHER_SYSTEM => new AgentSystem(self::OTHER_SYSTEM, 'Druhý sál', 'evo6', ''),
            ]),
            $this->clock,
            $locks,
            $this->queue,
            new LiveEventIntake(new InMemoryLiveStateStore(), new InProcessLiveEventPublisher(), $this->clock, new LockFactory(new InMemoryStore())),
            heartbeatSeconds: self::HEARTBEAT,
            programs: $this->updates,
        );
    }

    /** @param array<string, mixed> $message */
    private function send(Device $device, array $message): void {
        $this->handler->handleBody($device, json_encode($message, JSON_THROW_ON_ERROR) . "\n");
    }

    /** The program starts: `hello` and the first state. */
    private function start(
        string  $version = '1.0.0',
        ?Device $device = null,
        string  $run = 'run1',
        ?string $agent = null,
        ?string $rolledBack = null,
        string  $console = 'STANDBY',
        array   $capabilities = ['liveEvent', 'program'],
    ): void {
        $device ??= $this->device;
        $this->consoles[$device->id] = ['console' => $console, 'queue' => 0, 'bus' => 'up'];
        $this->send($device, [
            'type'   => 'hello',
            'v'      => 0,
            'system' => (string) $device->systemId,
            'agent'  => $agent ?? 'lac-agent ' . $version . ' windows/386 go1.27.5',
            'run'    => $run,
            'capabilities' => $capabilities,
        ] + ($rolledBack === null ? [] : ['updateFailed' => ['version' => $rolledBack, 'reason' => 'unhealthy']]));
        $this->heartbeat($device);
    }

    private function heartbeat(Device $device): void {
        $console = $this->consoles[$device->id];
        $this->send($device, [
            'type'    => 'state',
            'console' => $console['console'],
            'bus'     => $console['bus'],
            'queue'   => ['pending' => $console['queue'], 'rejected' => 0],
        ]);
    }

    /** The console is in this state from now on, and the program says so. */
    private function console(string $console, int $waiting = 0, ?Device $device = null): void {
        $device ??= $this->device;
        $this->consoles[$device->id] = ['console' => $console, 'queue' => $waiting, 'bus' => 'up'];
        $this->heartbeat($device);
    }

    /** Time passes with every program that started sending its heartbeat. */
    private function pass(int $seconds): void {
        for ($gone = 0; $gone < $seconds; $gone += self::HEARTBEAT) {
            $this->clock->sleep(self::HEARTBEAT);
            foreach ([$this->device, $this->other] as $device) {
                if (isset($this->consoles[$device->id])) {
                    $this->heartbeat($device);
                }
            }
        }
    }

    /** How many `update` commands LAC has sent the program so far. */
    private function asked(?Device $device = null): int {
        $device ??= $this->device;
        return count(array_filter(
            array_keys($this->queue->pushed),
            fn (int $i): bool => $this->queue->pushedTo[$i] === $device->id
                && $this->queue->pushed[$i]->type === AgentCommandType::UPDATE,
        ));
    }

    private function reply(bool $ok, ?string $message = null, ?string $code = null): void {
        $command = $this->queue->pushed[array_key_last($this->queue->pushed)];
        $this->send($this->device, array_filter(
            ['type' => 'reply', 'id' => $command->id, 'ok' => $ok, 'message' => $message, 'code' => $code],
            static fn ($value) => $value !== null,
        ));
    }

    private function view(?Device $device = null): ProgramUpdateView {
        $status = new AgentStatusReader($this->registry, $this->store, $this->clock, self::HEARTBEAT)
            ->forDevice($device ?? $this->device);
        return $this->updates->view($status);
    }

    private function offered(?Device $device = null): bool {
        return $this->updates->offer($device ?? $this->device) !== null;
    }

    #[Test]
    public function a_program_of_the_same_version_is_never_asked(): void {
        $this->start('1.1.0');
        $this->pass(3600);

        self::assertSame(0, $this->asked());
        self::assertFalse($this->offered());
        self::assertSame(ProgramUpdateView::CURRENT, $this->view()->state);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function otherVersions(): iterable {
        yield 'older' => ['1.0.0'];
        yield 'newer' => ['2.5.0'];
    }

    #[Test]
    #[DataProvider('otherVersions')]
    public function a_program_of_another_version_is_asked_once_after_a_few_quiet_minutes(string $running): void {
        $this->start($running);
        $this->pass(ProgramUpdates::QUIET_SECONDS - 2 * self::HEARTBEAT);
        self::assertSame(0, $this->asked());
        self::assertFalse($this->offered(), 'also when it asks by itself');
        self::assertSame(ProgramUpdateView::WAIT_SOON, $this->view()->reason);

        $this->pass(2 * self::HEARTBEAT);

        self::assertSame(1, $this->asked());
        self::assertTrue($this->offered());
        self::assertSame(ProgramUpdateView::UPDATING, $this->view()->state);
        $this->pass(5 * 60);
        self::assertSame(1, $this->asked(), 'one command at a time');
    }

    #[Test]
    public function a_lac_that_goes_back_takes_the_program_back_with_it(): void {
        $this->start('1.1.0');
        $this->pass(3600);

        $this->lac('1.0.0');
        $this->pass(ProgramUpdates::QUIET_SECONDS + self::HEARTBEAT);

        self::assertSame(1, $this->asked());
        self::assertSame('1.0.0', $this->view()->belonging);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function games(): iterable {
        yield 'armed' => ['ARMED'];
        yield 'running' => ['PLAYING'];
        yield 'downloading' => ['DOWNLOAD'];
    }

    #[Test]
    #[DataProvider('games')]
    public function never_during_a_game_and_after_one_only_after_a_long_quiet(string $console): void {
        $this->start();
        $this->console($console);
        $this->pass(3600);
        self::assertSame(0, $this->asked());
        self::assertFalse($this->offered());
        self::assertSame(ProgramUpdateView::WAIT_GAME, $this->view()->reason);

        $this->console('STANDBY');
        $this->pass(ProgramUpdates::EVENING_QUIET_SECONDS - 60);
        self::assertSame(0, $this->asked(), 'not in the middle of an evening');
        self::assertSame(ProgramUpdateView::WAIT_EVENING, $this->view()->reason);

        $this->pass(90);
        self::assertSame(1, $this->asked());
    }

    #[Test]
    public function a_restart_of_the_console_pc_ends_the_wait_of_the_evening(): void {
        $this->start();
        $this->console('PLAYING');
        $this->console('STANDBY');

        $this->start(run: 'run2');
        $this->pass(ProgramUpdates::QUIET_SECONDS + self::HEARTBEAT);

        self::assertSame(1, $this->asked());
    }

    #[Test]
    public function a_game_loaded_from_lac_holds_the_update_though_the_console_stands_by(): void {
        $this->start();
        $this->clock->sleep(self::HEARTBEAT);
        $this->store->recordLoad(self::SYSTEM, $this->clock->now());

        $this->pass(ProgramUpdates::LOAD_HOLD_SECONDS);
        self::assertSame(0, $this->asked());

        $this->pass(ProgramUpdates::EVENING_QUIET_SECONDS - ProgramUpdates::LOAD_HOLD_SECONDS);
        self::assertSame(1, $this->asked());
    }

    #[Test]
    public function not_while_results_wait_to_be_sent(): void {
        $this->start();
        $this->console('STANDBY', waiting: 2);
        $this->pass(3600);

        self::assertSame(0, $this->asked());
        self::assertFalse($this->offered());
        self::assertSame(ProgramUpdateView::WAIT_RESULTS, $this->view()->reason);

        $this->console('STANDBY');
        $this->pass(ProgramUpdates::QUIET_SECONDS + self::HEARTBEAT);
        self::assertSame(1, $this->asked(), 'waiting results are no game of the evening');
    }

    #[Test]
    public function not_while_the_console_says_nothing_of_itself(): void {
        $this->start(console: 'UNKNOWN');
        $this->pass(3600);

        self::assertSame(0, $this->asked());
        self::assertSame(ProgramUpdateView::WAIT_CONSOLE, $this->view()->reason);
    }

    #[Test]
    public function a_silence_of_the_program_starts_the_quiet_minutes_anew(): void {
        $this->start();
        $this->pass(ProgramUpdates::QUIET_SECONDS - self::HEARTBEAT);
        $this->clock->sleep(600);
        self::assertSame(ProgramUpdateView::OFFLINE, $this->view()->state);

        $this->heartbeat($this->device);

        self::assertSame(0, $this->asked());
    }

    #[Test]
    public function a_damaged_file_is_not_offered_and_said(): void {
        $this->folder->damage('1.1.0');
        $this->start();
        $this->pass(3600);

        self::assertSame(0, $this->asked());
        self::assertSame(ProgramUpdateView::MISSING, $this->view()->state);
    }

    #[Test]
    public function a_rolled_back_version_is_said_and_not_tried_again_until_a_person_asks(): void {
        $this->start();
        $this->pass(ProgramUpdates::QUIET_SECONDS + self::HEARTBEAT);
        $this->updates->downloading($this->device);

        // The new version did not reach LAC, the old one is back and says so.
        $this->start(run: 'run2', rolledBack: '1.1.0');
        $this->pass(8 * 3600);

        self::assertSame(1, $this->asked(), 'no loop');
        self::assertFalse($this->offered(), 'nor when it asks by itself');
        $view = $this->view();
        self::assertSame([ProgramUpdateView::FAILED, ProgramUpdate::ROLLED_BACK, 'unhealthy'], [$view->state, $view->reason, $view->detail]);

        $this->updates->retry($this->device);
        $this->pass(self::HEARTBEAT);
        self::assertSame(2, $this->asked());
        self::assertTrue($this->updates->offer($this->device)?->retry, 'the program may install it once more');

        // It fails again: said again, and again not repeated.
        $this->updates->downloading($this->device);
        $this->start(run: 'run3', rolledBack: '1.1.0');
        $this->pass(8 * 3600);
        self::assertSame(2, $this->asked());
        self::assertSame(ProgramUpdate::ROLLED_BACK, $this->view()->reason);
    }

    #[Test]
    public function an_update_the_program_could_not_make_is_not_repeated(): void {
        $this->start();
        $this->pass(ProgramUpdates::QUIET_SECONDS + self::HEARTBEAT);

        $this->reply(false, 'update: sha256 does not match', 'internal');
        $this->pass(8 * 3600);

        self::assertSame(1, $this->asked());
        self::assertFalse($this->offered());
        $view = $this->view();
        self::assertSame([ProgramUpdate::ERROR, 'update: sha256 does not match'], [$view->reason, $view->detail]);

        $this->updates->retry($this->device);
        $this->pass(self::HEARTBEAT);
        self::assertSame(2, $this->asked(), 'at once, the console stands by');
    }

    #[Test]
    public function a_new_version_of_lac_starts_afresh_after_a_failure(): void {
        $this->start('0.9.0');
        $this->pass(ProgramUpdates::QUIET_SECONDS + self::HEARTBEAT);
        $this->reply(false, 'update: download failed', 'internal');

        $this->lac('1.0.0');
        $this->pass(ProgramUpdates::QUIET_SECONDS + self::HEARTBEAT);

        self::assertSame(2, $this->asked());
    }

    #[Test]
    public function a_program_that_took_the_file_and_came_back_unchanged_failed(): void {
        $this->start();
        $this->pass(ProgramUpdates::QUIET_SECONDS + self::HEARTBEAT);
        $this->updates->downloading($this->device);

        $this->start(run: 'run2');
        $this->pass(3600);

        self::assertSame(1, $this->asked());
        self::assertSame(ProgramUpdate::NOT_INSTALLED, $this->view()->reason);
    }

    #[Test]
    public function a_program_that_took_the_file_and_did_not_restart_failed(): void {
        $this->start();
        $this->pass(ProgramUpdates::QUIET_SECONDS + self::HEARTBEAT);
        $this->updates->downloading($this->device);

        $this->pass(ProgramUpdates::SWITCH_SECONDS + self::HEARTBEAT);

        self::assertSame(ProgramUpdate::NOT_INSTALLED, $this->view()->reason);
    }

    #[Test]
    public function a_game_that_starts_during_the_download_puts_the_update_off_without_a_failure(): void {
        $this->start();
        $this->pass(ProgramUpdates::QUIET_SECONDS + self::HEARTBEAT);
        $this->updates->downloading($this->device);
        $this->console('ARMED');
        $this->reply(false, 'a game started during the download', 'busy');
        $this->pass(900);
        $this->console('STANDBY');

        self::assertSame(ProgramUpdateView::WAITING, $this->view()->state);
        $this->pass(ProgramUpdates::EVENING_QUIET_SECONDS + self::HEARTBEAT);
        self::assertSame(2, $this->asked());
    }

    #[Test]
    public function a_program_that_installs_the_version_is_done(): void {
        $this->start();
        $this->pass(ProgramUpdates::QUIET_SECONDS + self::HEARTBEAT);
        $this->updates->downloading($this->device);
        $this->reply(true, 'installing 1.1.0, restarting');

        $this->start('1.1.0', run: 'run2');

        self::assertSame(ProgramUpdateView::CURRENT, $this->view()->state);
        self::assertNull($this->store->programUpdate($this->device->id));
    }

    #[Test]
    public function a_program_that_never_answers_is_asked_twice_and_no_more(): void {
        $this->start();
        $this->pass(8 * 3600);

        self::assertSame(2, $this->asked());
        self::assertSame(ProgramUpdate::NO_ANSWER, $this->view()->reason);
    }

    #[Test]
    public function a_program_of_before_the_name_lmxcontrol_is_never_asked(): void {
        $this->start(capabilities: ['liveEvent']);
        $this->pass(3600);

        self::assertSame(0, $this->asked());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function programsWithoutSelfUpdate(): iterable {
        yield 'a development build' => ['lac-agent dev windows/386 go1.27.5'];
        yield 'the simulator' => ['lac-agent 1.0.0 (simulated games, no arena)'];
        yield 'another system than Windows' => ['lac-agent 1.0.0 linux/amd64 go1.27.5'];
    }

    #[Test]
    #[DataProvider('programsWithoutSelfUpdate')]
    public function a_program_that_cannot_update_itself_is_said_and_never_asked(string $agent): void {
        $this->start(agent: $agent);
        $this->pass(3600);

        self::assertSame(0, $this->asked());
        self::assertFalse($this->offered());
        self::assertSame(ProgramUpdateView::UNSUPPORTED, $this->view()->state);
    }

    #[Test]
    public function a_program_too_old_for_the_command_is_said_and_not_asked_again(): void {
        $this->start();
        $this->pass(ProgramUpdates::QUIET_SECONDS + self::HEARTBEAT);

        $this->reply(false, 'unexpected message type update', 'invalid');
        $this->pass(8 * 3600);

        self::assertSame(1, $this->asked());
        self::assertSame(ProgramUpdateView::UNSUPPORTED, $this->view()->state);
    }

    #[Test]
    public function each_system_goes_its_own_way(): void {
        $this->start();
        $this->start(device: $this->other);
        $this->console('PLAYING');

        $this->pass(ProgramUpdates::QUIET_SECONDS + self::HEARTBEAT);

        self::assertSame(0, $this->asked());
        self::assertSame(1, $this->asked($this->other));
        self::assertSame(ProgramUpdateView::WAIT_GAME, $this->view()->reason);
        self::assertSame(ProgramUpdateView::UPDATING, $this->view($this->other)->state);
    }

    #[Test]
    public function no_version_of_lac_leaves_every_program_alone(): void {
        $this->lac(null);
        $this->start();
        $this->pass(3600);

        self::assertSame(0, $this->asked());
        self::assertSame(ProgramUpdateView::UNPINNED, $this->view()->state);
    }
}
