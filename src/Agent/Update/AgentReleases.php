<?php

declare(strict_types=1);

namespace App\Agent\Update;

use App\Agent\AgentStatus;

/**
 * The releases of the LaserMaxx PC program (lac-agent) that this LAC can hand out: one folder per version, holding what
 * `build-agent.sh` of lac-agent writes (`lac-agent-windows-386.exe`, `lac-agent-windows-amd64.exe`, `SHA256SUMS`). The
 * folder's name is the version. A file whose SHA-256 is not the one of `SHA256SUMS` is never handed out.
 */
final readonly class AgentReleases
{
    /** Runs on every Windows the program supports, and its profile writer needs it. */
    public const string DEFAULT_ARCHITECTURE = '386';
    public const array ARCHITECTURES = ['386', 'amd64'];
    /** At most 40 characters, as the chosen version is stored. */
    private const string VERSION_PATTERN = '/^(?=.{1,40}$)\d+\.\d+\.\d+(-[0-9A-Za-z.-]+)?$/D';
    private const string CHECKSUMS = 'SHA256SUMS';

    private string $dir;
    private bool $configured;

    /**
     * @param string $dir The folder of the releases, relative to the application or absolute; empty for
     *                    `private/lac-agent`
     */
    public function __construct(string $dir = '') {
        $this->configured = $dir !== '';
        $dir = $dir === '' ? PRIVATE_DIR . 'lac-agent' : $dir;
        $this->dir = rtrim(str_starts_with($dir, '/') ? $dir : ROOT . $dir, '/') . '/';
    }

    /**
     * Whether the version chosen for a system, not running there yet, cannot be handed out. Only then is the file
     * checked: hashing a release at every page load is not free.
     */
    public function cannotHandOutChoice(AgentStatus $status): bool {
        $chosen = $status->device?->updateVersion;
        return $chosen !== null
            && $chosen !== $status->programVersion()
            && $this->file($chosen, $status->programArchitecture() ?? self::DEFAULT_ARCHITECTURE) === null;
    }

    /**
     * Whether LAC_AGENT_RELEASES names a folder that cannot be read. The default one may well not be there.
     */
    public function isSetFolderUnreadable(): bool {
        return $this->configured && ! (is_dir($this->dir) && is_readable($this->dir));
    }

    /**
     * The release for a console PC with no chosen version: the newest without a suffix, a dated or test build only when
     * there is no other.
     */
    public function newest(): ?string {
        $versions = $this->versions();
        return array_find($versions, static fn (string $version): bool => ! str_contains($version, '-')) ?? $versions[0] ?? null;
    }

    /**
     * @return list<string> Newest first; a release before the suffixed builds of its number
     */
    public function versions(): array {
        $versions = [];
        foreach (is_dir($this->dir) ? (scandir($this->dir) ?: []) : [] as $name) {
            if (preg_match(self::VERSION_PATTERN, $name) === 1 && is_file($this->dir . $name . '/' . self::CHECKSUMS)) {
                $versions[] = $name;
            }
        }
        // `version_compare` alone would put `1.0.0-20261231` above `1.0.0`.
        $number = static fn (string $version): string => explode('-', $version, 2)[0];
        usort($versions, static fn (string $a, string $b): int => version_compare($number($b), $number($a))
            ?: str_contains($a, '-') <=> str_contains($b, '-')
            ?: version_compare($b, $a));
        return $versions;
    }

    /**
     * The program of one version, after its checksum was verified; null when there is none that can be handed out.
     */
    public function file(string $version, string $architecture = self::DEFAULT_ARCHITECTURE): ?AgentReleaseFile {
        if (preg_match(self::VERSION_PATTERN, $version) !== 1 || ! in_array($architecture, self::ARCHITECTURES, true)) {
            return null;
        }
        $name = 'lac-agent-windows-' . $architecture . '.exe';
        $path = $this->dir . $version . '/' . $name;
        $expected = $this->checksum($this->dir . $version . '/' . self::CHECKSUMS, $name);
        if ($expected === null || ! is_file($path) || ! is_readable($path)) {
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
     * The line of the file in a `sha256sum` list (`<hash>  <name>`, or `<hash> *<name>` for binary mode).
     */
    private function checksum(string $list, string $name): ?string {
        $lines = is_readable($list) ? file($list, FILE_IGNORE_NEW_LINES) : false;
        foreach ($lines ?: [] as $line) {
            if (preg_match('/^([0-9a-fA-F]{64})[ \t]+\*?(\S+)\s*$/', $line, $matches) === 1 && $matches[2] === $name) {
                return strtolower($matches[1]);
            }
        }
        return null;
    }
}
