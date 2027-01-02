<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\App;
use App\Devices\DeviceRegistry;
use App\Models\System;
use App\Models\SystemType;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Tests\Support\InProcessClient;
use ZipArchive;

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
    private SystemType $systemType;

    protected function setUp(): void {
        $this->systemType = System::get(self::SYSTEM_ID)->type;
        $this->type(SystemType::EVO6);
        $registry = App::getServiceByType(DeviceRegistry::class);
        self::assertInstanceOf(DeviceRegistry::class, $registry);
        $this->registry = $registry;
        $this->revoke();
    }

    protected function tearDown(): void {
        $this->type($this->systemType);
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

    private function hello(string $token): void {
        $hello = InProcessClient::send(
            'POST',
            '/api/agent/v0/messages',
            json_encode(['type' => 'hello', 'v' => 0, 'system' => (string) self::SYSTEM_ID, 'run' => 'r'], JSON_THROW_ON_ERROR) . "\n",
            ['X-Device-Token' => $token, 'Content-Type' => 'application/x-ndjson'],
        );
        self::assertSame(200, $hello->getStatusCode());
        self::assertStringContainsString('"welcome"', (string) $hello->getBody());
    }

    /**
     * The token of the download: the pairing file itself, or the one in the archive with the program.
     */
    private static function token(ResponseInterface $download): string {
        $content = (string) $download->getBody();
        if (str_contains($download->getHeaderLine('Content-Disposition'), 'filename="lac-agent.zip"')) {
            $file = (string) tempnam(sys_get_temp_dir(), 'pairing-test-');
            file_put_contents($file, $content);
            $zip = new ZipArchive();
            self::assertTrue($zip->open($file, ZipArchive::RDONLY));
            $content = (string) $zip->getFromName('lac-agent-pairing.json');
            $zip->close();
            unlink($file);
        }
        $token = json_decode($content, true, flags: JSON_THROW_ON_ERROR)['token'];
        self::assertIsString($token);
        return $token;
    }

    /**
     * Saved as the settings save it, so that nothing cached keeps the earlier type for the tests that follow.
     */
    private function type(SystemType $type): void {
        $system = System::get(self::SYSTEM_ID);
        $system->type = $type;
        self::assertTrue($system->save());
        $system->clearCache();
        System::clearModelCache();
    }

    #[Test]
    public function a_new_token_has_to_say_hello_before_the_switch_can_be_turned_on(): void {
        $this->hello(self::token($this->program('pairing', '{"lac":"https://192.168.1.10"}')));
        self::assertSame('online', $this->programStatus()['state']);

        $token = self::token($this->program('pairing', '{"lac":"https://192.168.1.10"}'));

        self::assertSame('offline', $this->programStatus()['state'], 'the program of the old token cannot call any more');
        self::assertSame(409, $this->program('control', '{"control":"1"}')->getStatusCode());
        $this->hello($token);
        self::assertSame(200, $this->program('control', '{"control":"1"}')->getStatusCode());
    }

    #[Test]
    public function a_console_the_program_cannot_drive_stays_on_the_old_control_and_is_listened_to(): void {
        $this->type(SystemType::LASERFORCE);
        $this->hello(self::token($this->program('pairing', '{"lac":"https://192.168.1.10"}')));

        $refused = $this->program('control', '{"control":"1"}');

        self::assertSame(409, $refused->getStatusCode());
        self::assertStringContainsString('ovládat neumí', json_decode((string) $refused->getBody(), true)['title']);
        self::assertFalse($this->programStatus()['control']);
        self::assertSame('online', $this->programStatus()['state']);
        self::assertStringContainsString('ovládat neumí', $this->settingsPage());
    }

    #[Test]
    public function an_evo5_console_is_switched_to_and_the_settings_say_it_sends_no_live_score(): void {
        $this->type(SystemType::EVO5);
        $this->hello(self::token($this->program('pairing', '{"lac":"https://192.168.1.10"}')));

        self::assertSame(200, $this->program('control', '{"control":"1"}')->getStatusCode());
        self::assertTrue($this->programStatus()['control']);
        self::assertStringContainsString('Konzole EVO-5 během hry neposílá zásahy ani body.', $this->settingsPage());
    }

    #[Test]
    public function a_console_pc_is_paired_switched_to_and_disconnected(): void {
        $download = $this->program('pairing', '{"lac":"https://192.168.1.10"}');

        self::assertSame(200, $download->getStatusCode(), (string) $download->getBody());
        self::assertSame('no-store', $download->getHeaderLine('Cache-Control'));
        $token = self::token($download);
        self::assertStringNotContainsString($token, $this->settingsPage(), 'the token is in the download only');

        // The program is not there yet: nothing to switch to.
        self::assertSame(409, $this->program('control', '{"control":"1"}')->getStatusCode());
        self::assertFalse($this->programStatus()['control']);

        $this->hello($token);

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
