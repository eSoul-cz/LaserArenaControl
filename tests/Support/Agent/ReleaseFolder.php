<?php

declare(strict_types=1);

namespace Tests\Support\Agent;

use App\Agent\Update\AgentReleases;

/**
 * A folder with the files of the console program, as `build-agent.sh` of lac-agent writes them, and the file that names
 * which version belongs to LAC. {@see remove()} takes away what it added, nothing else: the folder may be the
 * application's own.
 */
final class ReleaseFolder
{
    /** @var list<string> */
    private array $added = [];
    /** @var array<string, array<string, string>> Checksums of what was built, by version and architecture */
    private array $built = [];
    /** @var list<string> */
    private array $pins = [];
    private readonly bool $created;

    public function __construct(public readonly string $dir) {
        $this->created = ! is_dir($dir) && mkdir($dir, 0o700, true);
    }

    public static function temporary(): self {
        return new self(sys_get_temp_dir() . '/lac-releases-' . bin2hex(random_bytes(6)));
    }

    public function add(string $version, string $content, string $architecture = '386'): self {
        $dir = $this->dir . '/' . $version;
        if ( ! is_dir($dir)) {
            mkdir($dir, 0o700);
            $this->added[] = $dir;
        }
        file_put_contents($this->path($version, $architecture), $content);
        $this->built[$version][$architecture] = hash('sha256', $content);
        return $this;
    }

    /**
     * Change a file after it was built: its checksum is not the one any more.
     */
    public function damage(string $version, string $architecture = '386'): self {
        file_put_contents($this->path($version, $architecture), 'cut short');
        return $this;
    }

    /**
     * The file that names the version of LAC, with the checksums of what was built for it.
     *
     * @return string Its path
     */
    public function pin(?string $version): string {
        $file = tempnam(sys_get_temp_dir(), 'lac-pin-');
        file_put_contents($file, json_encode(['version' => $version, 'sha256' => $this->built[$version ?? ''] ?? []]));
        return $this->pins[] = $file;
    }

    public function remove(): void {
        foreach ($this->added as $dir) {
            array_map(unlink(...), glob($dir . '/*') ?: []);
            rmdir($dir);
        }
        array_map(unlink(...), $this->pins);
        $this->added = $this->pins = [];
        if ($this->created) {
            rmdir($this->dir);
        }
    }

    private function path(string $version, string $architecture): string {
        return $this->dir . '/' . $version . '/' . sprintf(AgentReleases::PROGRAM_FILE, $architecture);
    }
}
