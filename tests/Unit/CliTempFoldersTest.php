<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A command run in a new container of the production image (`docker compose run --entrypoint php`) finds `temp/` empty:
 * the start script that makes its folders has not run.
 */
final class CliTempFoldersTest extends TestCase
{
    private string $root = '';

    #[Test]
    public function the_console_starts_with_an_empty_temp_folder(): void {
        $this->root = sys_get_temp_dir() . '/lac-image-' . uniqid('', true);
        foreach (['', '/temp', '/private', '/bin', '/include'] as $folder) {
            mkdir($this->root . $folder);
        }
        // Copies, so that ROOT is this folder; the rest is the application's
        copy(ROOT . 'bin/console', $this->root . '/bin/console');
        foreach (glob(ROOT . 'include/*.php') ?: [] as $file) {
            copy($file, $this->root . '/include/' . basename($file));
        }
        copy(ROOT . 'tests/private/config.ini', $this->root . '/private/config.ini');
        foreach (['vendor', 'src', 'config', 'templates', 'languages', 'assets', 'routes', 'texts', 'composer.json'] as $name) {
            if (file_exists(ROOT . $name)) {
                symlink(ROOT . $name, $this->root . '/' . $name);
            }
        }

        $output = [];
        exec('cd ' . escapeshellarg($this->root) . ' && ' . escapeshellarg(PHP_BINARY) . ' bin/console list 2>&1', $output, $exit);

        self::assertSame(0, $exit, implode("\n", $output));
        self::assertStringContainsString('games:cutover', implode("\n", $output));
    }

    protected function tearDown(): void {
        if ($this->root !== '') {
            exec('rm -rf ' . escapeshellarg($this->root));
        }
    }
}
