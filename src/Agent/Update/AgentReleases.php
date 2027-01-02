<?php

declare(strict_types=1);

namespace App\Agent\Update;

use JsonException;

/**
 * The one release of the LaserMaxx PC program (lac-agent) that belongs to this LAC, and its files.
 *
 * Which release it is, is part of LAC: `config/console-program.json` names the version and the SHA-256 of both builds.
 * The files lie in one folder per version, holding what `build-agent.sh` of lac-agent writes
 * (`LMXControl-windows-386.exe`, `LMXControl-windows-amd64.exe`). A file with another SHA-256 than the one of the pin is
 * never handed out.
 */
final class AgentReleases
{
    /** Runs on every Windows the program supports, and its profile writer needs it. */
    public const string DEFAULT_ARCHITECTURE = '386';
    public const array ARCHITECTURES = ['386', 'amd64'];
    public const string VERSION_PATTERN = '/^\d+\.\d+\.\d+(-[0-9A-Za-z.-]+)?$/D';
    /** The file of one build in its version's folder, by architecture; the one place that names it. */
    public const string PROGRAM_FILE = 'LMXControl-windows-%s.exe';

    private readonly string $dir;
    private readonly bool $configured;
    private readonly string $pinFile;
    /** @var array{version: string|null, sha256: array<array-key, string>}|null Read once: it changes only with LAC */
    private ?array $pin = null;

    /**
     * @param string $dir The folder of the releases, relative to the application or absolute; empty for
     *                    `private/lac-agent`
     * @param string $pin The file that names the release of this LAC; empty for `config/console-program.json`
     */
    public function __construct(string $dir = '', string $pin = '') {
        $this->configured = $dir !== '';
        $this->dir = rtrim($this->absolute($dir === '' ? PRIVATE_DIR . 'lac-agent' : $dir), '/') . '/';
        $this->pinFile = $this->absolute($pin === '' ? 'config/console-program.json' : $pin);
    }

    /**
     * The version of the program that belongs to this LAC; null when none does yet.
     */
    public function version(): ?string {
        return $this->pin()['version'];
    }

    /**
     * The program of this LAC's version, after its checksum was verified; null when there is none that can be handed
     * out. Reads the whole file, so ask only when it is about to matter.
     */
    public function file(string $architecture = self::DEFAULT_ARCHITECTURE): ?AgentReleaseFile {
        $version = $this->version();
        $expected = $this->pin()['sha256'][$architecture] ?? null;
        $path = $this->path($architecture);
        if ($version === null || $expected === null || $path === null) {
            return null;
        }
        $hash = hash_file('sha256', $path);
        $size = filesize($path);
        if ($hash === false || $size === false || ! hash_equals($expected, $hash)) {
            return null;
        }
        return new AgentReleaseFile($version, $architecture, $path, $hash, $size);
    }

    /**
     * Whether LAC holds a file for this version at all, without verifying it.
     */
    public function isPresent(string $architecture = self::DEFAULT_ARCHITECTURE): bool {
        return $this->path($architecture) !== null;
    }

    /**
     * Whether LAC_AGENT_RELEASES names a folder that cannot be read. The default one may well not be there.
     */
    public function isSetFolderUnreadable(): bool {
        return $this->configured && ! (is_dir($this->dir) && is_readable($this->dir));
    }

    private function path(string $architecture): ?string {
        $version = $this->version();
        if ($version === null || ! in_array($architecture, self::ARCHITECTURES, true)) {
            return null;
        }
        $path = $this->dir . $version . '/' . sprintf(self::PROGRAM_FILE, $architecture);
        return is_file($path) && is_readable($path) ? $path : null;
    }

    /**
     * @return array{version: string|null, sha256: array<array-key, string>} PHP keys "386" as an integer
     */
    private function pin(): array {
        if ($this->pin !== null) {
            return $this->pin;
        }
        $this->pin = ['version' => null, 'sha256' => []];
        $content = is_readable($this->pinFile) ? file_get_contents($this->pinFile) : false;
        try {
            $data = $content === false ? null : json_decode($content, true, 4, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $data = null;
        }
        $version = is_array($data) ? ($data['version'] ?? null) : null;
        // The version names a folder, so nothing but a version is taken.
        if ( ! is_string($version) || preg_match(self::VERSION_PATTERN, $version) !== 1) {
            return $this->pin;
        }
        $checksums = [];
        foreach (self::ARCHITECTURES as $architecture) {
            $checksum = $data['sha256'][$architecture] ?? null;
            if (is_string($checksum) && preg_match('/^[0-9a-f]{64}$/D', $checksum) === 1) {
                $checksums[$architecture] = $checksum;
            }
        }
        return $this->pin = ['version' => $version, 'sha256' => $checksums];
    }

    private function absolute(string $path): string {
        return str_starts_with($path, '/') ? $path : ROOT . $path;
    }
}
