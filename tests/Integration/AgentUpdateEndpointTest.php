<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Agent\State\AgentStateStore;
use App\Agent\Update\AgentReleases;
use App\Agent\Update\ProgramUpdates;
use App\Core\App;
use App\Devices\DeviceRegistry;
use App\Devices\DeviceType;
use App\Devices\IssuedToken;
use App\Http\Controllers\Api\AgentEndpoint;
use App\Http\Controllers\Api\AgentUpdateEndpoint;
use App\Http\Controllers\Settings\ConsoleProgramSettings;
use App\Http\Controllers\Settings\SystemsSettings;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Tests\Support\Agent\ReleaseFolder;
use Tests\Support\InProcessClient;
use Tests\Unit\ProgramUpdatesTest;

/**
 * The self-update of the console PC's program through the real application: the version that belongs to LAC, the
 * manifest, the file and the settings (`docs/protocol.md` of lac-agent, "Self-update"). When LAC offers it is covered by
 * {@see ProgramUpdatesTest}; here a program that has waited long enough is set up in Redis.
 *
 * Needs the database installed (`bin/console install`) and Redis; run with `composer test:integration`.
 */
final class AgentUpdateEndpointTest extends TestCase
{
    private const int SYSTEM_ID = 1;
    private const string VERSION = '999.0.0-test.1';

    private DeviceRegistry $registry;
    private AgentStateStore $store;
    private IssuedToken $agent;
    private ReleaseFolder $releases;

    protected function setUp(): void {
        $registry = App::getServiceByType(DeviceRegistry::class);
        $store = App::getServiceByType(AgentStateStore::class);
        self::assertInstanceOf(DeviceRegistry::class, $registry);
        self::assertInstanceOf(AgentStateStore::class, $store);
        $this->registry = $registry;
        $this->store = $store;
        $this->revoke();
        $this->agent = $registry->register(DeviceType::AGENT, 'update test', self::SYSTEM_ID);
        $this->releases = ReleaseFolder::temporary()
            ->add(self::VERSION, 'MZ the program of this LAC')
            ->add(self::VERSION, 'MZ the program of this LAC, 64 bit', 'amd64');
        $this->useLacOf($this->releases->pin(self::VERSION));
    }

    protected function tearDown(): void {
        $this->store->forgetProgramUpdate($this->agent->device->id);
        $this->releases->remove();
        $this->revoke();
        $this->forgetServices();
    }

    /** The application as one whose version file is this one. */
    private function useLacOf(string $pin): void {
        $this->forgetServices();
        App::getContainer()->addService('agent.releases', new AgentReleases($this->releases->dir, $pin));
    }

    /**
     * Drop what holds the version of LAC: the container builds each anew when it is next asked.
     */
    private function forgetServices(): void {
        $container = App::getContainer();
        $names = ['agent.releases', 'agent.programUpdates', 'agent.messages', 'console.pairing'];
        foreach ([AgentEndpoint::class, AgentUpdateEndpoint::class, ConsoleProgramSettings::class, SystemsSettings::class] as $class) {
            array_push($names, ...$container->findByType($class));
        }
        foreach ($names as $name) {
            $container->removeService($name);
        }
    }

    private function revoke(): void {
        $agent = $this->registry->agentForSystem(self::SYSTEM_ID);
        if ($agent !== null) {
            $this->registry->revoke($agent->id);
        }
    }

    private function get(string $path, ?string $token = null): ResponseInterface {
        return InProcessClient::send('GET', $path, headers: ['X-Device-Token' => $token ?? $this->agent->token]);
    }

    private function manifest(string $os = 'windows', string $arch = '386', string $running = '1.0.0'): ResponseInterface {
        return $this->get('/api/agent/v0/update?os=' . $os . '&arch=' . $arch . '&version=' . $running);
    }

    /**
     * @param array<string, mixed> $message
     */
    private function say(array $message): string {
        return (string) InProcessClient::send(
            'POST',
            '/api/agent/v0/messages',
            json_encode($message, JSON_THROW_ON_ERROR) . "\n",
            ['X-Device-Token' => $this->agent->token, 'Content-Type' => 'application/x-ndjson'],
        )->getBody();
    }

    /**
     * A program that has stood by long enough: it says hello and stands by, and its quiet minutes are made to have
     * passed.
     */
    private function program(string $version): void {
        self::assertStringContainsString('"welcome"', $this->say([
            'type'   => 'hello',
            'v'      => 0,
            'system' => (string) self::SYSTEM_ID,
            'agent'  => 'lac-agent ' . $version . ' windows/386 go1.27.5',
            'capabilities' => ['liveEvent', 'program'],
            'run'    => 'u' . $version,
        ]));
        $this->standBy();
        $update = $this->store->programUpdate($this->agent->device->id);
        if ($update !== null) {
            $update->quietSince -= ProgramUpdates::QUIET_SECONDS;
            $this->store->saveProgramUpdate($this->agent->device->id, $update);
        }
    }

    private function standBy(): string {
        return $this->say(['type' => 'state', 'console' => 'STANDBY', 'queue' => ['pending' => 0, 'rejected' => 0]]);
    }

    private function page(): string {
        return (string) InProcessClient::send(
            'GET',
            '/settings/systems?system=' . self::SYSTEM_ID,
            headers: ['Accept' => 'text/html', 'X-Requested-With' => null],
        )->getBody();
    }

    private function card(): string {
        $response = InProcessClient::send(
            'GET',
            '/settings/systems/' . self::SYSTEM_ID . '/program/version',
            headers: ['Accept' => 'text/html'],
        );
        self::assertSame(200, $response->getStatusCode());
        return (string) $response->getBody();
    }

    #[Test]
    public function a_program_is_asked_and_offered_the_version_of_lac(): void {
        $this->program('1.0.0');
        self::assertStringContainsString('"type":"update"', $this->standBy(), 'asked in the answer to a state');

        $response = $this->manifest();
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame([
            'version' => self::VERSION,
            'url'     => 'update/' . self::VERSION . '/windows-386',
            'sha256'  => hash('sha256', 'MZ the program of this LAC'),
            'size'    => strlen('MZ the program of this LAC'),
        ], json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR));
        self::assertSame(204, $this->manifest(os: 'linux')->getStatusCode());
        self::assertSame(204, $this->manifest(running: self::VERSION)->getStatusCode());

        $file = $this->get('/api/agent/v0/update/' . self::VERSION . '/windows-386');
        self::assertSame(200, $file->getStatusCode());
        self::assertSame('MZ the program of this LAC', (string) $file->getBody());
        self::assertSame((string) strlen('MZ the program of this LAC'), $file->getHeaderLine('Content-Length'));
        self::assertSame(404, $this->get('/api/agent/v0/update/1.0.0/windows-386')->getStatusCode(), 'only its own version');
        self::assertSame(404, $this->get('/api/agent/v0/update/' . self::VERSION . '/linux-386')->getStatusCode());
        self::assertStringContainsString('Aktualizuje se.', $this->card());
    }

    #[Test]
    public function a_call_without_the_programs_token_is_refused(): void {
        foreach (['', 'garbage', '1.' . str_repeat('a', 43)] as $token) {
            self::assertSame(401, $this->get('/api/agent/v0/update?os=windows&arch=386', $token)->getStatusCode());
            self::assertSame(401, $this->get('/api/agent/v0/update/' . self::VERSION . '/windows-386', $token)->getStatusCode());
        }
    }

    #[Test]
    public function the_settings_show_both_versions_and_why_it_waits(): void {
        self::assertStringContainsString('Po připojení LMXControl sám přejde', $this->page());

        $this->program(self::VERSION);
        self::assertStringContainsString('LMXControl je ve správné verzi.', $this->card());

        $this->program('1.0.0');
        $this->say(['type' => 'state', 'console' => 'PLAYING', 'queue' => ['pending' => 0, 'rejected' => 0]]);
        $page = $this->page();
        self::assertStringContainsString('Patří k této verzi LAC', $page);
        self::assertStringContainsString('rozehraná hra', $page);
        self::assertStringContainsString('data-pending', $this->card(), 'the card asks again while it waits');
    }

    #[Test]
    public function a_damaged_file_is_not_handed_out_and_the_settings_say_it(): void {
        $this->program('1.0.0');
        $this->releases->damage(self::VERSION);

        self::assertStringNotContainsString('"type":"update"', $this->standBy());
        self::assertSame(409, $this->manifest()->getStatusCode());
        self::assertSame(404, $this->get('/api/agent/v0/update/' . self::VERSION . '/windows-386')->getStatusCode());
        self::assertStringContainsString('chybí nebo je poškozený', $this->card());
    }

    #[Test]
    public function a_failed_version_is_offered_again_only_after_a_person_asks(): void {
        $this->program('1.0.0');
        self::assertSame(1, preg_match('/"type":"update","id":"(\w+)"/', $this->standBy(), $command));
        $this->say(['type' => 'reply', 'id' => $command[1], 'ok' => false, 'code' => 'internal', 'message' => 'update: download failed']);

        self::assertSame(204, $this->manifest()->getStatusCode());
        $card = $this->card();
        self::assertStringContainsString('update: download failed', $card);
        self::assertStringContainsString('Zkusit znovu', $card);
        self::assertStringNotContainsString('data-pending', $card, 'nothing changes by itself');

        $response = InProcessClient::send('POST', '/settings/systems/' . self::SYSTEM_ID . '/program/retry', '{}');
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertStringContainsString('"type":"update"', $this->standBy());
        self::assertTrue(json_decode((string) $this->manifest()->getBody(), true)['retry']);
    }
}
