<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\App;
use App\Devices\DeviceRegistry;
use App\Models\System;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Tests\Support\InProcessClient;

/**
 * Connecting a console PC and switching its control in the settings, through the real application: the pairing file's
 * token signs the program in, and the switch holds from the next request.
 *
 * Needs the database installed (`bin/console install`) and Redis; run with `composer test:integration`.
 */
final class ConsoleProgramSettingsTest extends TestCase
{
    private const int SYSTEM_ID = 1;

    private DeviceRegistry $registry;

    protected function setUp(): void {
        System::get(self::SYSTEM_ID);
        $registry = App::getServiceByType(DeviceRegistry::class);
        self::assertInstanceOf(DeviceRegistry::class, $registry);
        $this->registry = $registry;
        $this->revoke();
    }

    protected function tearDown(): void {
        $this->revoke();
    }

    private function revoke(): void {
        $agent = $this->registry->agentForSystem(self::SYSTEM_ID);
        if ($agent !== null) {
            $this->registry->revoke($agent->id);
        }
    }

    private function program(string $action, ?string $json = '{}'): ResponseInterface {
        return InProcessClient::send('POST', '/settings/systems/' . self::SYSTEM_ID . '/program/' . $action, $json);
    }

    /**
     * @return array<string, mixed> The status of the system as the operator's panel reads it
     */
    private function programStatus(): array {
        $response = InProcessClient::send('GET', '/api/agents');
        foreach (json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR)['agents'] as $agent) {
            if ($agent['system']['id'] === self::SYSTEM_ID) {
                return $agent;
            }
        }
        self::fail('The system is missing.');
    }

    private function settingsPage(): string {
        $response = InProcessClient::send(
            'GET',
            '/settings/systems?system=' . self::SYSTEM_ID,
            headers: ['Accept' => 'text/html', 'X-Requested-With' => null],
        );
        self::assertSame(200, $response->getStatusCode());
        return (string) $response->getBody();
    }

    #[Test]
    public function a_console_pc_is_paired_switched_to_and_disconnected(): void {
        $download = $this->program('pairing', '{"lac":"https://192.168.1.10"}');

        self::assertSame(200, $download->getStatusCode(), (string) $download->getBody());
        self::assertSame('attachment; filename="lac-agent-pairing.json"', $download->getHeaderLine('Content-Disposition'));
        self::assertSame('no-store', $download->getHeaderLine('Cache-Control'));
        $token = json_decode((string) $download->getBody(), true, flags: JSON_THROW_ON_ERROR)['token'];
        self::assertStringNotContainsString($token, $this->settingsPage(), 'the token is in the download only');

        // The program is not there yet: nothing to switch to.
        self::assertSame(409, $this->program('control', '{"control":"1"}')->getStatusCode());
        self::assertFalse($this->programStatus()['control']);

        $hello = InProcessClient::send(
            'POST',
            '/api/agent/v0/messages',
            json_encode(['type' => 'hello', 'v' => 0, 'system' => (string) self::SYSTEM_ID, 'run' => 'r'], JSON_THROW_ON_ERROR) . "\n",
            ['X-Device-Token' => $token, 'Content-Type' => 'application/x-ndjson'],
        );
        self::assertSame(200, $hello->getStatusCode());
        self::assertStringContainsString('"welcome"', (string) $hello->getBody());

        self::assertSame(200, $this->program('control', '{"control":"1"}')->getStatusCode());
        self::assertTrue($this->programStatus()['control']);

        self::assertSame(200, $this->program('control', '{"control":"0"}')->getStatusCode());
        self::assertFalse($this->programStatus()['control']);
        self::assertSame('online', $this->programStatus()['state'], 'the program stays connected');

        self::assertSame(200, $this->program('revoke')->getStatusCode());
        self::assertSame('none', $this->programStatus()['state']);
    }

    #[Test]
    public function the_settings_warn_when_the_program_drives_the_console_and_is_not_connected(): void {
        $this->program('pairing', '{"lac":"https://192.168.1.10"}');
        self::assertStringNotContainsString('alert alert-danger', $this->settingsPage());

        $this->registry->setConsoleControl(self::SYSTEM_ID, true);

        self::assertStringContainsString('Konzole se ovládá novým programem', $this->settingsPage());
    }

    #[Test]
    public function an_address_the_console_pc_cannot_reach_is_refused_with_its_reason(): void {
        $response = $this->program('pairing', '{"lac":"http://localhost"}');

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('localhost', json_decode((string) $response->getBody(), true)['title']);
        self::assertNull($this->registry->agentForSystem(self::SYSTEM_ID));
    }
}
