<?php

declare(strict_types=1);

namespace App\Devices;

use App\Agent\Update\AgentReleaseFile;
use App\Agent\Update\AgentReleases;
use RuntimeException;
use ZipArchive;

/**
 * Connecting a console PC: registers the system's agent (or issues it a new token) and writes the pairing file its
 * program `lac-agent` sets itself up from (format version 1: `lac-agent-pairing.json`, unknown keys are an error).
 * With a release of the program at hand ({@see AgentReleases}), both come in one archive.
 *
 * For a console the program can drive, the file asks it to take commands: whether LAC sends any is the system's switch
 * in the settings ({@see DeviceRegistry::setConsoleControl()}), off for a new program and after a new token. For another
 * console it only listens.
 */
readonly class ConsolePairing
{
    public const string FILE_NAME = 'lac-agent-pairing.json';
    public const string PROGRAM_NAME = 'lac-agent.exe';

    /**
     * @param string $caFile PEM file of the certificate authority (or the self-signed certificate) of LAC, when
     *                       Windows does not trust LAC's certificate by itself
     */
    public function __construct(
        private DeviceRegistry $registry,
        private AgentReleases  $releases,
        private string         $caFile = '',
    ) {
    }

    /**
     * The version of the program a download for the system carries: the one chosen for it, else the newest. Null
     * when LAC holds no release, the download is then the pairing file alone.
     */
    public function programVersion(?int $systemId = null): ?string {
        $agent = $systemId === null ? null : $this->registry->agentForSystem($systemId);
        return $agent->updateVersion ?? $this->releases->newest();
    }

    /**
     * The old token of an already connected program stops working, once the download with the new one is ready.
     *
     * @param string $lacUrl  The address of LAC as the console PC reaches it
     * @param bool   $control Whether the program can drive this system's console
     *
     * @throws PairingException
     * @throws DeviceRegistryException
     */
    public function pair(int $systemId, string $name, string $lacUrl, bool $control): PairingDownload {
        // Everything that can be refused is refused before a token is issued: issuing one ends the old one.
        [$url, $secure] = $this->checkUrl($lacUrl);
        $ca = $secure ? $this->caCertificate() : '';
        if ($this->releases->isSetFolderUnreadable()) {
            throw new PairingException(
                lang('Složku s vydáními programu z nastavení LAC_AGENT_RELEASES se nepodařilo přečíst.', context: 'errors'),
            );
        }
        $version = $this->programVersion($systemId);
        $program = $version === null ? null : $this->releases->file($version);
        if ($version !== null && $program === null) {
            throw new PairingException(
                sprintf(lang('Soubor programu verze %s na LAC chybí nebo nesouhlasí s kontrolním součtem.', context: 'errors'), $version),
            );
        }
        $file = fn (string $token): PairingDownload => $this->download($program, [
            'pairing'           => 1,
            'lac'               => $url,
            'system'            => (string) $systemId,
            'token'             => $token,
            'allowInsecureHTTP' => ! $secure,
            'caCertificate'     => $ca,
            // The powers, mines and missing vests of the live screen come from the console's lists, which the program
            // only reads, and only when it is told to.
            'options'           => ['control' => $control, 'powers' => $control, 'noShots' => $control],
        ]);

        $agent = $this->registry->agentForSystem($systemId);
        if ($agent === null) {
            return $file($this->registry->register(DeviceType::AGENT, $name, $systemId)->token);
        }
        $download = null;
        $this->registry->rotate($agent->id, static function (string $token) use ($file, &$download): void {
            $download = $file($token);
        });
        assert($download instanceof PairingDownload);
        return $download;
    }

    /**
     * @param array<string, mixed> $pairing
     */
    private function download(?AgentReleaseFile $program, array $pairing): PairingDownload {
        $json = json_encode($pairing, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
        return $program === null
            ? new PairingDownload(self::FILE_NAME, 'application/json', $json)
            : new PairingDownload('lac-agent.zip', 'application/zip', $this->archive($program->path, $json));
    }

    /**
     * @return array{string, bool} The address without a trailing slash and whether it is `https`
     * @throws PairingException
     */
    private function checkUrl(string $lacUrl): array {
        $url = rtrim(trim($lacUrl), '/');
        $parts = parse_url($url);
        $scheme = strtolower($parts['scheme'] ?? '');
        $host = strtolower($parts['host'] ?? '');
        if (
            ($scheme !== 'http' && $scheme !== 'https')
            || $host === ''
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['query'])
            || isset($parts['fragment'])
        ) {
            throw new PairingException(lang('Zadejte adresu LAC, například https://192.168.1.10.', context: 'errors'));
        }
        if ($host === 'localhost' || $host === '[::1]' || str_starts_with($host, '127.')) {
            throw new PairingException(
                lang('Adresa „localhost“ vede z počítače konzole na něj samotný. Zadejte adresu počítače s LAC v síti.', context: 'errors'),
            );
        }
        return [$url, $scheme === 'https'];
    }

    /**
     * Only the certificates of the file: a private key kept beside them never leaves LAC.
     *
     * @throws PairingException
     */
    private function caCertificate(): string {
        if ($this->caFile === '') {
            return '';
        }
        $file = $this->path($this->caFile);
        $pem = is_file($file) && is_readable($file) ? (string) file_get_contents($file) : '';
        if (preg_match_all('~-----BEGIN CERTIFICATE-----[A-Za-z0-9+/=\s]+-----END CERTIFICATE-----~', $pem, $matches) === 0) {
            throw new PairingException(lang('Certifikát z nastavení LAC_AGENT_CA_FILE se nepodařilo přečíst.', context: 'errors'));
        }
        return str_replace("\r", '', implode("\n", $matches[0])) . "\n";
    }

    private function path(string $path): string {
        return str_starts_with($path, '/') ? $path : ROOT . $path;
    }

    private function archive(string $program, string $json): string {
        $file = tempnam(TMP_DIR, 'pairing-');
        if ($file === false) {
            throw new RuntimeException('Cannot create a temporary file for the pairing archive.');
        }
        try {
            $zip = new ZipArchive();
            if (
                $zip->open($file, ZipArchive::OVERWRITE) !== true
                || ! $zip->addFile($program, self::PROGRAM_NAME)
                || ! $zip->addFromString(self::FILE_NAME, $json)
                || ! $zip->close()
            ) {
                throw new RuntimeException('Cannot write the pairing archive.');
            }
            $content = file_get_contents($file);
            if ($content === false) {
                throw new RuntimeException('Cannot read the pairing archive.');
            }
            return $content;
        } finally {
            // It holds the token.
            if (is_file($file)) {
                unlink($file);
            }
        }
    }
}
