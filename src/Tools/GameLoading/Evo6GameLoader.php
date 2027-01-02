<?php

declare(strict_types=1);

namespace App\Tools\GameLoading;

use App\Tools\Console\StyleSettingsFile;
use Lsr\Exceptions\TemplateDoesNotExistException;

/**
 * @phpstan-import-type GameData from LasermaxxGameLoader
 * @phpstan-import-type MetaLoadData from LasermaxxLoadData
 */
class Evo6GameLoader extends LasermaxxGameLoader
{
    use MusicLoading;

    public const string DI_NAME = 'evo6.gameLoader';
    public const string MUSIC_FILE = LMX_DIR . 'music/evo6.mp3';

    /**
     * Prepare a game for loading
     *
     * @param  GameData  $data
     *
     * @return MetaLoadData Metadata
     * @throws TemplateDoesNotExistException
     */
    public function loadGame(array $data): array {
        $loadData = $this->loadLasermaxxGame($data);

        // Render the game info into a load file
        $content = $this->latte->viewToString('gameFiles/evo6', $loadData->getParams());
        $loadDir = GameLoadDirectory::for($this->system);
        if (file_exists($loadDir) && is_dir($loadDir)) {
            // Before the load file: the settings of an earlier game are never read beside a newer one
            StyleSettingsFile::delete($loadDir);
            file_put_contents(trailingSlashIt($loadDir) . '0000.game', $content);
            if ($this->setup?->settings !== null) {
                StyleSettingsFile::write($loadDir, $this->setup->title, $this->setup->settings, $this->setup->meta);
            }
        }

        // Set up a correct music file
        if (isset($loadData->meta['music'])) {
            $this->loadOrPlanMusic((int) $loadData->meta['music']);
        }

        return $loadData->meta;
    }
}
