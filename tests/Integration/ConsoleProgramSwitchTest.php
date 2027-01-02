<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Agent\AgentStatusReader;
use App\Agent\Commands\AgentCommand;
use App\Agent\Commands\AgentCommandService;
use App\Agent\Commands\AgentReply;
use App\Core\App;
use App\Devices\DeviceRegistry;
use App\Devices\DeviceType;
use App\Devices\IssuedToken;
use App\Http\Controllers\Settings\ConsoleProgramSettings;
use App\Models\System;
use App\Models\SystemType;
use Lsr\Db\DB;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Tests\Support\Agent\InMemoryAgentCommandQueue;
use Tests\Support\InProcessClient;

/**
 * Who drives the console and the console program, as the settings ask the program on the console PC.
 *
 * Needs the database installed (`bin/console install`) and Redis; run with `composer test:integration`.
 */
final class ConsoleProgramSwitchTest extends TestCase
{
    private const int SYSTEM_ID = 1;

    private IssuedToken $agent;
    private DeviceRegistry $registry;
    private SystemType $systemType;
    private InMemoryAgentCommandQueue $queue;
    /** The code the program refuses the next commands with; null: it does them. */
    private ?string $refusal = null;
    /** @var array<string, object> */
    private array $restore = [];

    protected function setUp(): void {
        $this->systemType = System::get(self::SYSTEM_ID)->type;
        $this->type(SystemType::EVO6);
        $registry = App::getServiceByType(DeviceRegistry::class);
        $reader = App::getServiceByType(AgentStatusReader::class);
        self::assertInstanceOf(DeviceRegistry::class, $registry);
        self::assertInstanceOf(AgentStatusReader::class, $reader);
        $this->registry = $registry;
        $agent = $registry->agentForSystem(self::SYSTEM_ID);
        if ($agent !== null) {
            $registry->revoke($agent->id);
        }
        $this->agent = $registry->register(DeviceType::AGENT, 'switch test', self::SYSTEM_ID);

        $this->queue = new InMemoryAgentCommandQueue();
        $this->queue->answer = fn (AgentCommand $c): AgentReply => new AgentReply($c->id, $this->refusal === null, $this->refusal, 'the console is playing');
        $container = App::getContainer();
        $this->restore['agent.commands'] = App::getService('agent.commands');
        $container->removeService('agent.commands');
        $container->addService('agent.commands', new AgentCommandService($registry, $reader, $this->queue));
        foreach ($container->findByType(ConsoleProgramSettings::class) as $name) {
            $this->restore[$name] = $container->getService($name);
            $container->removeService($name);
        }
    }

    protected function tearDown(): void {
        $container = App::getContainer();
        foreach ($this->restore as $name => $service) {
            $container->removeService($name);
            $container->addService($name, $service);
        }
        $this->type($this->systemType);
        DB::delete('devices', ['id_device = %i', $this->agent->device->id]);
    }

    private function type(SystemType $type): void {
        $system = System::get(self::SYSTEM_ID);
        $system->type = $type;
        self::assertTrue($system->save());
        $system->clearCache();
        System::clearModelCache();
    }

    /**
     * @param list<string>             $capabilities
     * @param array<string, mixed>|null $program
     * @return list<array<string, mixed>> LAC's answers
     */
    private function connect(array $capabilities = ['program'], ?array $program = null): array {
        $messages = [['type' => 'hello', 'v' => 0, 'system' => (string) self::SYSTEM_ID, 'run' => 'r', 'agent' => 'lac-agent 1.0.0 windows/386 go1.27', 'capabilities' => $capabilities]];
        if ($program !== null) {
            $messages[] = ['type' => 'state', 'at' => '2027-01-02T12:00:00Z', 'console' => 'STANDBY', 'program' => $program];
        }
        $response = InProcessClient::send(
            'POST',
            '/api/agent/v0/messages',
            implode('', array_map(static fn (array $m): string => json_encode($m, JSON_THROW_ON_ERROR) . "\n", $messages)),
            ['X-Device-Token' => $this->agent->token, 'Content-Type' => 'application/x-ndjson'],
        );
        self::assertSame(200, $response->getStatusCode());
        return array_map(
            static fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR),
            array_values(array_filter(explode("\n", (string) $response->getBody()))),
        );
    }

    private function settings(string $action, string $json): ResponseInterface {
        return InProcessClient::send('POST', '/settings/systems/' . self::SYSTEM_ID . '/program/' . $action, $json);
    }

    private function card(): string {
        $response = InProcessClient::send('GET', '/settings/systems/' . self::SYSTEM_ID . '/program/state', headers: ['Accept' => 'text/html', 'X-Requested-With' => null]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        return (string) $response->getBody();
    }

    private function drives(): bool {
        return $this->registry->agentForSystem(self::SYSTEM_ID)?->consoleControl === true;
    }

    /** @return list<string> */
    private function sent(): array {
        return array_map(static fn (AgentCommand $c): string => $c->type->value, $this->queue->pushed);
    }

    #[Test]
    public function the_switch_moves_to_lmxcontrol_only_once_the_old_one_is_replaced(): void {
        $this->connect();
        $this->refusal = 'console';

        self::assertSame(409, $this->settings('control', '{"control":"1"}')->getStatusCode());
        self::assertFalse($this->drives(), 'two programs would drive the console');

        $this->refusal = null;
        self::assertSame(200, $this->settings('control', '{"control":"1"}')->getStatusCode());
        self::assertTrue($this->drives());
        self::assertSame(['takeControl', 'takeControl'], $this->sent());

        // The way back moves even when the program refuses.
        $this->refusal = 'busy';
        self::assertSame(200, $this->settings('control', '{"control":"0"}')->getStatusCode());
        self::assertFalse($this->drives());
        self::assertSame('releaseControl', $this->sent()[2]);
    }

    #[Test]
    public function the_program_learns_the_switch_when_it_connects(): void {
        self::assertFalse($this->connect()[0]['drive']);
        $this->registry->setConsoleControl(self::SYSTEM_ID, true);
        self::assertTrue($this->connect()[0]['drive']);
    }

    #[Test]
    public function a_console_stop_is_asked_of_the_program_and_its_refusal_is_said(): void {
        $this->connect();
        $this->refusal = 'busy';

        $refused = $this->settings('console', '{"action":"stop"}');

        self::assertSame(409, $refused->getStatusCode());
        self::assertStringContainsString('Teď to nejde', json_decode((string) $refused->getBody(), true)['title']);
        $this->refusal = null;
        self::assertSame(200, $this->settings('console', '{"action":"restart"}')->getStatusCode());
        self::assertSame(400, $this->settings('console', '{"action":"kill"}')->getStatusCode());
        self::assertSame(['consoleStop', 'consoleRestart'], $this->sent());
    }

    #[Test]
    public function an_older_program_is_switched_without_being_asked_and_gets_no_console_commands(): void {
        $this->connect([]);

        self::assertSame(200, $this->settings('control', '{"control":"1"}')->getStatusCode());
        self::assertSame(409, $this->settings('console', '{"action":"stop"}')->getStatusCode());
        self::assertSame([], $this->sent());
    }

    #[Test]
    public function the_card_says_who_drives_and_how_the_last_task_ended(): void {
        $this->connect(program: ['control' => 'givenBack', 'old' => 'running', 'console' => 'stopped', 'modes' => 'variations', 'task' => ['name' => 'consoleStop', 'outcome' => 'done']]);

        $card = $this->card();

        self::assertStringContainsString('vrátil ovládání starému LMXControl', $card);
        self::assertStringContainsString('Ukončení konzole', $card);
        self::assertMatchesRegularExpression('~value="stop"[^>]*disabled~', $card, 'a stopped console cannot be stopped');
        self::assertDoesNotMatchRegularExpression('~value="start"[^>]*disabled~', $card);
    }
}
