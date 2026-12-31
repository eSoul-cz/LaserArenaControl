<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Core\App;
use App\Core\Workers\SavedSettings;
use Lsr\Core\Config;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * A RoadRunner worker lives through many requests and tasks: what one of them leaves in a shared service, a static
 * property or the loaded configuration must not be what the next one gets.
 */
final class WorkerStateTest extends TestCase
{
    #[Test]
    public function the_config_file_written_while_a_worker_lives_is_read_by_its_next_request(): void {
        $config = App::getInstance()->config;
        $iniFile = new ReflectionProperty(Config::class, 'iniFile');
        $loaded = new ReflectionProperty(Config::class, 'config');
        $before = [$iniFile->getValue($config), $loaded->getValue($config)];
        $file = (string) tempnam(sys_get_temp_dir(), 'lac-config');
        try {
            $iniFile->setValue($config, $file);
            file_put_contents($file, "[General]\nCACHE_VERSION = 7\n");
            SavedSettings::reload();
            $first = App::getInstance()->getCacheVersion();

            file_put_contents($file, "[General]\nCACHE_VERSION = 8\n");
            SavedSettings::reload();

            self::assertSame($first + 1, App::getInstance()->getCacheVersion());
        } finally {
            $iniFile->setValue($config, $before[0]);
            $loaded->setValue($config, $before[1]);
            @unlink($file);
            // Reading the file again cached the configuration of this test
            @unlink(TMP_DIR . 'config.cache');
        }
    }
}
