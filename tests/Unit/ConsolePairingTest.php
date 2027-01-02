<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Agent\Update\AgentReleases;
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
use Tests\Support\Agent\ReleaseFolder;
use ZipArchive;

final class ConsolePairingTest extends TestCase
{
    private const string CERTIFICATE = "-----BEGIN CERTIFICATE-----\nMIIBszCCAVmgAwIBAgIUQ2F0\n-----END CERTIFICATE-----";

    private DeviceRegistry $registry;
    private ReleaseFolder $releases;
    /** @var list<string> */
    private array $files = [];

    protected function setUp(): void {
        $this->registry = new DeviceRegistry(new InMemoryDeviceStore(), new MockClock('2026-12-22 10:00:00'));
        $this->releases = ReleaseFolder::temporary();
    }

    private function pairing(string $caFile = ''): ConsolePairing {
        $releases = new AgentReleases($this->releases->dir, $this->releases->pin('1.1.0'));
        return new ConsolePairing($this->registry, $releases, $caFile);
    }

    protected function tearDown(): void {
        foreach ($this->files as $file) {
            unlink($file);
        }
        $this->releases->remove();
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

        self::assertSame('LMXControl-pairing.json', $download->fileName);
        $data = self::json($download);
        // The program refuses a file with a key it does not know.
        self::assertSame(
            ['pairing', 'lac', 'system', 'token', 'allowInsecureHTTP', 'caCertificate', 'options', 'language'],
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
        $data = self::json($this->pairing($this->file(self::CERTIFICATE))->pair(3, 'Sál', 'http://10.0.0.2:8080', true, true));

        self::assertTrue($data['allowInsecureHTTP']);
        self::assertSame('', $data['caCertificate'], 'no certificate without TLS');
    }

    #[Test]
    public function only_the_certificates_of_the_configured_file_leave_lac(): void {
        $ca = $this->file("-----BEGIN PRIVATE KEY-----\nc2VjcmV0\n-----END PRIVATE KEY-----\r\n" . str_replace("\n", "\r\n", self::CERTIFICATE) . "\r\n");

        $data = self::json($this->pairing($ca)->pair(3, 'Sál', 'https://lac.arena', true, true));

        self::assertSame(self::CERTIFICATE . "\n", $data['caCertificate']);
    }

    #[Test]
    public function the_program_of_lacs_version_comes_in_one_archive_with_its_pairing_file(): void {
        $this->releases->add('1.1.0', 'MZ program 1.1')->add('1.2.0', 'MZ program 1.2');

        self::assertSame('MZ program 1.1', $this->program($this->pairing()->pair(3, 'Sál', 'https://lac.arena', true, true)));
    }

    private function program(PairingDownload $download): string {
        self::assertSame('LMXControl.zip', $download->fileName);
        $zip = new ZipArchive();
        self::assertTrue($zip->open($this->file($download->content), ZipArchive::RDONLY));
        $program = (string) $zip->getFromName('LMXControl.exe');
        $json = (string) $zip->getFromName('LMXControl-pairing.json');
        self::assertNotNull($this->registry->authenticate((string) json_decode($json, true)['token']));
        $zip->close();
        return $program;
    }

    /**
     * @return iterable<string, array{string, string, bool}> address, CA file, a damaged program
     */
    public static function refused(): iterable {
        yield 'no address' => ['', '', false];
        yield 'no scheme' => ['192.168.1.10', '', false];
        yield 'another scheme' => ['ftp://lac.arena', '', false];
        yield 'with a query' => ['https://lac.arena/?a=1', '', false];
        yield 'localhost' => ['http://localhost:8080', '', false];
        yield 'loopback' => ['https://127.0.0.1', '', false];
        yield 'a CA file that is not there' => ['https://lac.arena', '/no/such/ca.pem', false];
        yield 'a program that does not match its checksum' => ['https://lac.arena', '', true];
    }

    #[Test]
    #[DataProvider('refused')]
    public function a_refused_request_leaves_the_connected_program_as_it_is(string $url, string $ca, bool $damaged): void {
        $token = self::json($this->pairing()->pair(3, 'Sál', 'https://lac.arena', true, true))['token'];
        self::assertIsString($token);

        try {
            $pairing = $this->pairing($ca);
            if ($damaged) {
                $this->releases->add('1.1.0', 'MZ built');
                $pairing = $this->pairing($ca);
                $this->releases->damage('1.1.0');
            }
            $pairing->pair(3, 'Sál', $url, true, true);
            self::fail('refused');
        } catch (PairingException) {
            self::assertNotNull($this->registry->authenticate($token));
        }
    }

    #[Test]
    public function a_release_folder_set_wrong_is_said_and_leaves_the_old_token(): void {
        $token = self::json($this->pairing()->pair(3, 'Sál', 'https://lac.arena', true, true))['token'];
        self::assertIsString($token);

        try {
            new ConsolePairing($this->registry, new AgentReleases('/no/such/releases'))->pair(3, 'Sál', 'https://lac.arena', true, true);
            self::fail('refused');
        } catch (PairingException $e) {
            self::assertStringContainsString('LAC_AGENT_RELEASES', $e->getMessage());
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
