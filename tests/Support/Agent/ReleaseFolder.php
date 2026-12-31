<?php

declare(strict_types=1);

namespace Tests\Support\Agent;

/**
 * A folder of releases of the console program, as `build-agent.sh` of lac-agent fills it. {@see remove()} takes away
 * what it added, nothing else: the folder may be the application's own.
 */
final class ReleaseFolder
{
    /** @var list<string> */
    private array $added = [];
    private readonly bool $created;

    public function __construct(public readonly string $dir) {
        $this->created = ! is_dir($dir) && mkdir($dir, 0o700, true);
    }

    public static function temporary(): self {
        return new self(sys_get_temp_dir() . '/lac-releases-' . bin2hex(random_bytes(6)));
    }

    /**
     * @param string|null $listed The content the checksum is of, when the file is not what was built
     */
    public function add(string $version, string $content, string $architecture = '386', ?string $listed = null): self {
        $dir = $this->dir . '/' . $version;
        if ( ! is_dir($dir)) {
            mkdir($dir, 0o700);
            $this->added[] = $dir;
        }
        $name = 'lac-agent-windows-' . $architecture . '.exe';
        file_put_contents($dir . '/' . $name, $content);
        file_put_contents($dir . '/SHA256SUMS', hash('sha256', $listed ?? $content) . '  ' . $name . "\n", FILE_APPEND);
        return $this;
    }

    public function remove(): void {
        foreach ($this->added as $dir) {
            array_map(unlink(...), glob($dir . '/*') ?: []);
            rmdir($dir);
        }
        $this->added = [];
        if ($this->created) {
            rmdir($this->dir);
        }
    }
}
