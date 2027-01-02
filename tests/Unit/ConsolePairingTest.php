<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Devices\ConsolePairing;
use App\Devices\DeviceRegistry;
use App\Devices\PairingDownload;
use App\Devices\PairingException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Clock\MockClock;
use Tests\Support\Agent\InMemoryDeviceStore;
use ZipArchive;

final class ConsolePairingTest extends TestCase
{
    private const string CERTIFICATE = "-----BEGIN CERTIFICATE-----\nMIIBszCCAVmgAwIBAgIUQ2F0\n-----END CERTIFICATE-----";

    private DeviceRegistry $registry;
    /** @var list<string> */
    private array $files = [];

    protected function setUp(): void {
        $this->registry = new DeviceRegistry(new InMemoryDeviceStore(), new MockClock('2026-12-22 10:00:00'));
    }

    /**
     * Never the installation's private directory: a program kept there would turn every download into an archive.
     */
    private function pairing(string $programFile = '', string $caFile = ''): ConsolePairing {
        return new ConsolePairing($this->registry, $programFile, $caFile, sys_get_temp_dir() . '/no-such-directory/');
    }

    protected function tearDown(): void {
        foreach ($this->files as $file) {
            unlink($file);
        }
    }

    private function file(string $content): string {
        $file = tempnam(sys_get_temp_dir(), 'pairing-test-');
        self::assertIsString($file);
        file_put_contents($file, $content);
        return $this->files[] = $file;
    }

    /**
     * @return array<string, mixed>
     */
    private static function json(PairingDownload $download): array {
        /** @var array<string, mixed> $data */
        $data = json_decode($download->content, true, flags: JSON_THROW_ON_ERROR);
        return $data;
    }

    #[Test]
    public function a_console_without_live_hits_is_driven_without_reading_its_lists(): void {
        $data = self::json($this->pairing()->pair(3, 'Sál', 'https://lac.arena', true, false));

        self::assertSame(['control' => true, 'powers' => false, 'noShots' => false], $data['options']);
    }

    #[Test]
    public function a_new_console_pc_gets_the_pairing_file_of_the_agreed_format(): void {
        $download = $this->pairing()->pair(3, 'Sál', ' https://192.168.1.10/ ', true, true);

        self::assertSame('lac-agent-pairing.json', $download->fileName);
        $data = self::json($download);
        // The program refuses a file with a key it does not know.
        self::assertSame(
            ['pairing', 'lac', 'system', 'token', 'allowInsecureHTTP', 'caCertificate', 'options'],
            array_keys($data),
        );
        self::assertSame(1, $data['pairing']);
        self::assertSame('https://192.168.1.10', $data['lac']);
        self::assertSame('3', $data['system']);
        self::assertFalse($data['allowInsecureHTTP']);
        self::assertSame('', $data['caCertificate']);
        self::assertSame(['control' => true, 'powers' => true, 'noShots' => true], $data['options']);
        self::assertIsString($data['token']);
        self::assertSame(3, $this->registry->authenticate($data['token'])?->systemId);
        self::assertFalse($this->registry->agentForSystem(3)?->consoleControl, 'it listens until somebody switches');
    }

    #[Test]
    public function a_second_file_ends_the_first_token_and_the_control(): void {
        $pairing = $this->pairing();
        $first = self::json($pairing->pair(3, 'Sál', 'https://lac.arena', true, true))['token'];
        $this->registry->setConsoleControl(3, true);

        $second = self::json($pairing->pair(3, 'Sál', 'https://lac.arena', true, true))['token'];

        self::assertIsString($first);
        self::assertIsString($second);
        self::assertNull($this->registry->authenticate($first));
        self::assertNotNull($this->registry->authenticate($second));
        self::assertCount(1, $this->registry->list(), 'the same device with a new token');
        self::assertFalse($this->registry->agentForSystem(3)?->consoleControl);
    }

    #[Test]
    public function lac_over_http_is_allowed_to_the_program_in_so_many_words(): void {
        $data = self::json($this->pairing(caFile: $this->file(self::CERTIFICATE))->pair(3, 'Sál', 'http://10.0.0.2:8080', true, true));

        self::assertTrue($data['allowInsecureHTTP']);
        self::assertSame('', $data['caCertificate'], 'no certificate without TLS');
    }

    #[Test]
    public function only_the_certificates_of_the_configured_file_leave_lac(): void {
        $ca = $this->file("-----BEGIN PRIVATE KEY-----\nc2VjcmV0\n-----END PRIVATE KEY-----\r\n" . str_replace("\n", "\r\n", self::CERTIFICATE) . "\r\n");

        $data = self::json($this->pairing(caFile: $ca)->pair(3, 'Sál', 'https://lac.arena', true, true));

        self::assertSame(self::CERTIFICATE . "\n", $data['caCertificate']);
    }

    #[Test]
    public function the_program_comes_in_one_archive_with_its_pairing_file(): void {
        $download = $this->pairing(programFile: $this->file('MZ program'))->pair(3, 'Sál', 'https://lac.arena', true, true);

        self::assertSame('lac-agent.zip', $download->fileName);
        $zip = new ZipArchive();
        self::assertTrue($zip->open($this->file($download->content), ZipArchive::RDONLY));
        self::assertSame('MZ program', $zip->getFromName('lac-agent.exe'));
        $json = (string) $zip->getFromName('lac-agent-pairing.json');
        self::assertNotNull($this->registry->authenticate((string) json_decode($json, true)['token']));
        $zip->close();
    }

    /**
     * @return iterable<string, array{string, string, string}> address, CA file, program file
     */
    public static function refused(): iterable {
        yield 'no address' => ['', '', ''];
        yield 'no scheme' => ['192.168.1.10', '', ''];
        yield 'another scheme' => ['ftp://lac.arena', '', ''];
        yield 'with a query' => ['https://lac.arena/?a=1', '', ''];
        yield 'localhost' => ['http://localhost:8080', '', ''];
        yield 'loopback' => ['https://127.0.0.1', '', ''];
        yield 'a CA file that is not there' => ['https://lac.arena', '/no/such/ca.pem', ''];
        yield 'a program that is not there' => ['https://lac.arena', '', '/no/such/lac-agent.exe'];
    }

    #[Test]
    #[DataProvider('refused')]
    public function a_refused_request_leaves_the_connected_program_as_it_is(string $url, string $ca, string $program): void {
        $token = self::json($this->pairing()->pair(3, 'Sál', 'https://lac.arena', true, true))['token'];
        self::assertIsString($token);

        try {
            $this->pairing($program, $ca)->pair(3, 'Sál', $url, true, true);
            self::fail('refused');
        } catch (PairingException) {
            self::assertNotNull($this->registry->authenticate($token));
        }
    }

    #[Test]
    public function a_console_the_program_cannot_drive_is_only_listened_to(): void {
        self::assertSame(
            ['control' => false, 'powers' => false, 'noShots' => false],
            self::json($this->pairing()->pair(3, 'Sál', 'https://lac.arena', false, true))['options'],
        );
    }

    #[Test]
    public function a_download_that_cannot_be_made_leaves_the_old_token(): void {
        $token = self::json($this->pairing()->pair(3, 'Sál', 'https://lac.arena', true, true))['token'];
        self::assertIsString($token);
        $agent = $this->registry->agentForSystem(3);
        self::assertNotNull($agent);

        try {
            $this->registry->rotate($agent->id, static fn () => throw new RuntimeException('disk full'));
            self::fail('the failure is passed on');
        } catch (RuntimeException) {
            self::assertNotNull($this->registry->authenticate($token));
        }
    }
}
