<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Agent\Update\AgentReleases;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\Agent\ReleaseFolder;

final class AgentReleasesTest extends TestCase
{
    private ReleaseFolder $folder;

    protected function setUp(): void {
        $this->folder = ReleaseFolder::temporary();
    }

    protected function tearDown(): void {
        $this->folder->remove();
    }

    #[Test]
    public function only_the_files_of_the_version_of_lac_are_handed_out(): void {
        $this->folder->add('1.0.0', 'MZ 1.0')->add('1.1.0', 'MZ 1.1')->add('1.1.0', 'MZ 1.1 64 bit', 'amd64')->add('2.0.0', 'MZ 2.0');
        $releases = new AgentReleases($this->folder->dir, $this->folder->pin('1.1.0'));

        $file = $releases->file();
        self::assertSame('1.1.0', $file?->version);
        self::assertSame(hash('sha256', 'MZ 1.1'), $file->sha256);
        self::assertSame(strlen('MZ 1.1'), $file->size);
        self::assertSame('MZ 1.1 64 bit', file_get_contents((string) $releases->file('amd64')?->path));
        self::assertNull($releases->file('arm64'));
    }

    #[Test]
    public function a_damaged_file_is_present_and_never_handed_out(): void {
        $this->folder->add('1.1.0', 'MZ 1.1');
        $releases = new AgentReleases($this->folder->dir, $this->folder->pin('1.1.0'));
        $this->folder->damage('1.1.0');

        self::assertTrue($releases->isPresent());
        self::assertNull($releases->file());
    }

    #[Test]
    public function without_a_version_or_its_files_there_is_nothing_to_hand_out(): void {
        $this->folder->add('1.0.0', 'MZ 1.0');

        $none = new AgentReleases($this->folder->dir, $this->folder->pin(null));
        self::assertNull($none->version());
        self::assertFalse($none->isPresent());

        $absent = new AgentReleases($this->folder->dir, $this->folder->pin('1.2.0'));
        self::assertSame('1.2.0', $absent->version());
        self::assertFalse($absent->isPresent());
        self::assertNull($absent->file());
    }

    #[Test]
    public function a_version_that_could_leave_the_folder_is_not_one(): void {
        $pin = $this->folder->pin(null);
        foreach (['../1.0.0', '1.0.0/..', 'latest', '1.0', ''] as $version) {
            file_put_contents($pin, json_encode(['version' => $version, 'sha256' => []]));
            self::assertNull(new AgentReleases($this->folder->dir, $pin)->version(), $version);
        }
        file_put_contents($pin, '{"version":');
        self::assertNull(new AgentReleases($this->folder->dir, $pin)->version());
    }

    /**
     * What CI checks when somebody names a new version: both checksums must be there and be checksums.
     */
    #[Test]
    public function the_version_the_repository_names_comes_with_both_checksums(): void {
        $pin = json_decode((string) file_get_contents(ROOT . 'config/console-program.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['version', 'sha256'], array_keys($pin));
        self::assertSame(AgentReleases::ARCHITECTURES, array_map(strval(...), array_keys($pin['sha256'])));

        if ($pin['version'] === null) {
            self::assertSame([null, null], array_values($pin['sha256']), 'no checksum without a version');
            return;
        }
        self::assertSame($pin['version'], new AgentReleases()->version());
        foreach ($pin['sha256'] as $checksum) {
            self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', (string) $checksum);
        }
    }
}
