<?php

declare(strict_types=1);

namespace App\Core\Workers;

use App\Core\App;
use App\Core\Info;
use App\DataObjects\Theme;
use App\Services\LaserLiga\LigaApi;

/**
 * A request or a job uses the settings as they are saved when it starts.
 */
final class SavedSettings
{
    /** The `config.ini` this process has read; null before the first request or task */
    private static ?string $configFile = null;

    public static function reload(): void {
        self::reloadConfigFile();
        Info::clearStaticCache();
        Theme::clearStaticCache();
        if (isset(LigaApi::$instance)) {
            LigaApi::$instance->reloadSettings();
        }
    }

    /**
     * The application itself writes `config.ini` (the version of its assets, the debug switch), and a process reads it
     * only when it starts.
     */
    private static function reloadConfigFile(): void {
        $config = App::getInstance()->config;
        $file = $config->getIniFile();
        if ($file === '') {
            return;
        }
        $content = file_get_contents($file);
        if ($content !== false && $content !== self::$configFile) {
            $config->clearCache();
            self::$configFile = $content;
        }
    }
}
