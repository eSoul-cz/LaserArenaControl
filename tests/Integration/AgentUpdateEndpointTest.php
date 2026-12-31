<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\App;
use App\Devices\DeviceRegistry;
use App\Devices\DeviceType;
use App\Devices\IssuedToken;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Tests\Support\Agent\ReleaseFolder;
use Tests\Support\InProcessClient;

/**
 * The self-update of the console PC's program through the real application: the version a person chooses in the
 * settings, the manifest and the file (`docs/protocol.md` of lac-agent, "Self-update").
 *
 * Needs the database installed (`bin/console install`) and Redis; run with `composer test:integration`.
 */
final class AgentUpdateEndpointTest extends TestCase
{
    private const int SYSTEM_ID = 1;
    private const string VERSION = '999.0.0-test.1';
    private const string DAMAGED = '999.0.0-test.0';

    private DeviceRegistry $registry;
    private IssuedToken $agent;
    private ReleaseFolder $releases;

    protected function setUp(): void {
        $registry = App::getServiceByType(DeviceRegistry::class);
        self::assertInstanceOf(DeviceRegistry::class, $registry);
        $this->registry = $registry;
        $this->revoke();
        $this->agent = $registry->register(DeviceType::AGENT, 'update test', self::SYSTEM_ID);
        $this->releases = new ReleaseFolder(PRIVATE_DIR . 'lac-agent')
            ->add(self::VERSION, 'MZ the chosen program')
            ->add(self::VERSION, 'MZ the chosen program, 64 bit', 'amd64')
            ->add(self::DAMAGED, 'MZ cut short', listed: 'MZ as built');
    }

    protected function tearDown(): void {
        $this->releases->remove();
        $this->revoke();
    }

    private function revoke(): void {
        $agent = $this->registry->agentForSystem(self::SYSTEM_ID);
        if ($agent !== null) {
            $this->registry->revoke($agent->id);
        }
    }

    private function choose(string $version): ResponseInterface {
        return InProcessClient::send(
            'POST',
            '/settings/systems/' . self::SYSTEM_ID . '/program/version',
            json_encode(['version' => $version], JSON_THROW_ON_ERROR),
        );
    }

    private function get(string $path, ?string $token = null): ResponseInterface {
        return InProcessClient::send('GET', $path, headers: ['X-Device-Token' => $token ?? $this->agent->token]);
    }

    private function manifest(string $os = 'windows', string $arch = '386'): ResponseInterface {
        return $this->get('/api/agent/v0/update?os=' . $os . '&arch=' . $arch . '&version=1.0.0');
    }

    #[Test]
    public function nothing_is_offered_until_a_person_chooses_a_version(): void {
        self::assertSame(204, $this->manifest()->getStatusCode());
        self::assertSame(404, $this->get('/api/agent/v0/update/' . self::VERSION . '/windows-386')->getStatusCode());
    }

    #[Test]
    public function the_chosen_version_is_offered_with_its_checksum_and_handed_out(): void {
        self::assertSame(200, $this->choose(self::VERSION)->getStatusCode());

        foreach (['386' => 'MZ the chosen program', 'amd64' => 'MZ the chosen program, 64 bit'] as $arch => $content) {
            $manifest = json_decode((string) $this->manifest(arch: (string) $arch)->getBody(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(
                [
                    'version' => self::VERSION,
                    'url'     => 'update/' . self::VERSION . '/windows-' . $arch,
                    'sha256'  => hash('sha256', $content),
                    'size'    => strlen($content),
                ],
                $manifest,
            );
            // The address is relative to the manifest's, as the program resolves it
            $file = $this->get('/api/agent/v0/' . $manifest['url']);
            self::assertSame(200, $file->getStatusCode());
            self::assertSame((string) strlen($content), $file->getHeaderLine('Content-Length'));
            self::assertSame($content, (string) $file->getBody());
        }

        self::assertSame(204, $this->manifest(os: 'linux')->getStatusCode());
        self::assertSame(404, $this->get('/api/agent/v0/update/' . self::DAMAGED . '/windows-386')->getStatusCode(), 'not chosen');

        self::assertSame(200, $this->choose('')->getStatusCode());
        self::assertSame(204, $this->manifest()->getStatusCode());
    }

    #[Test]
    public function a_file_that_does_not_match_its_checksum_is_never_handed_out(): void {
        // Damaged after it was chosen: a damaged one cannot be chosen.
        $this->registry->setUpdateVersion(self::SYSTEM_ID, self::DAMAGED);

        self::assertSame(409, $this->manifest()->getStatusCode());
        self::assertSame(404, $this->get('/api/agent/v0/update/' . self::DAMAGED . '/windows-386')->getStatusCode());
    }

    #[Test]
    public function a_call_without_the_programs_token_is_refused(): void {
        $this->choose(self::VERSION);

        foreach (['', 'garbage', '1.' . str_repeat('a', 43)] as $token) {
            self::assertSame(401, $this->get('/api/agent/v0/update?os=windows&arch=386', $token)->getStatusCode());
            self::assertSame(401, $this->get('/api/agent/v0/update/' . self::VERSION . '/windows-386', $token)->getStatusCode());
        }
    }

    #[Test]
    public function only_a_release_lac_holds_can_be_chosen_and_the_settings_show_it(): void {
        self::assertSame(400, $this->choose('1.2.3')->getStatusCode());
        self::assertSame(400, $this->choose('../private')->getStatusCode());
        self::assertNull($this->registry->agentForSystem(self::SYSTEM_ID)?->updateVersion);

        $this->choose(self::VERSION);
        $page = (string) InProcessClient::send(
            'GET',
            '/settings/systems?system=' . self::SYSTEM_ID,
            headers: ['Accept' => 'text/html', 'X-Requested-With' => null],
        )->getBody();
        self::assertMatchesRegularExpression('~<option value="' . preg_quote(self::VERSION) . '" selected~', $page);
    }

    #[Test]
    public function a_damaged_release_cannot_be_chosen(): void {
        $response = $this->choose(self::DAMAGED);

        self::assertSame(409, $response->getStatusCode());
        self::assertStringContainsString(self::DAMAGED, json_decode((string) $response->getBody(), true)['title']);
        self::assertNull($this->registry->agentForSystem(self::SYSTEM_ID)?->updateVersion);
    }

    #[Test]
    public function the_settings_say_whether_the_chosen_version_runs(): void {
        $this->hello('1.0.0');
        self::assertStringContainsString('Program běží ve verzi 1.0.0. Dokud žádnou nevyberete', $this->page());

        $this->choose(self::VERSION);
        self::assertStringContainsString('Program zatím běží ve verzi 1.0.0, vybraná je ' . self::VERSION, $this->page());

        $this->hello(self::VERSION);
        self::assertStringContainsString('Program běží ve vybrané verzi ' . self::VERSION, $this->page());

        $this->registry->setUpdateVersion(self::SYSTEM_ID, self::DAMAGED);
        self::assertStringContainsString('Soubor vybrané verze ' . self::DAMAGED . ' na LAC chybí', $this->page());
    }

    #[Test]
    public function a_version_the_program_rolled_back_is_said_to_have_failed(): void {
        $this->choose(self::VERSION);
        $this->hello('1.0.0');
        self::assertStringContainsString('data-pending', $this->versionState(), 'the card asks again while it waits');

        $this->hello('1.0.0', ['version' => self::VERSION, 'reason' => 'restarts']);

        foreach ([$this->page(), $this->versionState()] as $html) {
            self::assertStringContainsString('Verze ' . self::VERSION . ' se nepodařila spustit, běží dál 1.0.0', $html);
            self::assertStringContainsString('opakovaně ukončila', $html);
            self::assertStringNotContainsString('data-pending', $html, 'nothing changes without another choice');
        }
    }

    private function versionState(): string {
        $response = InProcessClient::send(
            'GET',
            '/settings/systems/' . self::SYSTEM_ID . '/program/version',
            headers: ['Accept' => 'text/html'],
        );
        self::assertSame(200, $response->getStatusCode());
        return (string) $response->getBody();
    }

    /**
     * @param array{version: string, reason: string}|null $failed
     */
    private function hello(string $version, ?array $failed = null): void {
        $response = InProcessClient::send(
            'POST',
            '/api/agent/v0/messages',
            json_encode(
                ['type' => 'hello', 'v' => 0, 'system' => (string) self::SYSTEM_ID, 'agent' => 'lac-agent ' . $version . ' windows/386 go1.27.5', 'run' => 'u' . $version] + ($failed === null ? [] : ['updateFailed' => $failed]),
                JSON_THROW_ON_ERROR,
            ) . "\n",
            ['X-Device-Token' => $this->agent->token, 'Content-Type' => 'application/x-ndjson'],
        );
        self::assertStringContainsString('"welcome"', (string) $response->getBody());
    }

    private function page(): string {
        return (string) InProcessClient::send(
            'GET',
            '/settings/systems?system=' . self::SYSTEM_ID,
            headers: ['Accept' => 'text/html', 'X-Requested-With' => null],
        )->getBody();
    }
}
