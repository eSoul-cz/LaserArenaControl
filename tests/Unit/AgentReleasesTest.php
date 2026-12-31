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
    public function the_releases_are_listed_newest_first(): void {
        foreach (['1.2.0', '1.10.0', '1.10.0-rc.1', '1.9.1'] as $version) {
            $this->folder->add($version, 'MZ ' . $version);
        }

        self::assertSame(['1.10.0', '1.10.0-rc.1', '1.9.1', '1.2.0'], new AgentReleases($this->folder->dir)->versions());
    }

    #[Test]
    public function a_file_is_handed_out_only_with_the_checksum_of_its_build(): void {
        $this->folder->add('1.0.0', 'MZ program')->add('1.0.0', 'MZ 64', 'amd64')->add('1.1.0', 'MZ damaged', listed: 'MZ built');
        $releases = new AgentReleases($this->folder->dir);

        $file = $releases->file('1.0.0');
        self::assertNotNull($file);
        self::assertSame([hash('sha256', 'MZ program'), 10, '386'], [$file->sha256, $file->size, $file->architecture]);
        self::assertSame('MZ 64', file_get_contents((string) $releases->file('1.0.0', 'amd64')?->path));
        self::assertNull($releases->file('1.1.0'), 'the file is not the one that was built');
        self::assertNull($releases->file('1.1.0', 'amd64'), 'no such file');
        self::assertNull($releases->file('1.0.0', 'arm64'));
        self::assertNull($releases->file('../1.0.0'));
    }
}
