<?php

declare(strict_types=1);

namespace App\Modes;

use Lsr\LgDomain\Exception\InvalidModeSettings;
use Lsr\LgDomain\Mode\Fork\ModeFork;
use Lsr\LgDomain\Mode\GameMode;
use Lsr\LgDomain\Mode\Pod\PodLayout;

/**
 * Changes of the arena: forks of the release's modes and the arena's pods.
 */
interface ModeEditor
{
    public function central(string $code): ?GameMode;

    public function fork(string $code): ?ModeFork;

    /**
     * Keeps the fork; one without differences is deleted. A named mode the fork adds without a console title gets one.
     *
     * @throws InvalidModeSettings When the mode it gives is not valid, its titles are not free or the console would have
     *                             too many styles
     */
    public function saveFork(ModeFork $fork): void;

    public function saveLayout(PodLayout $layout): void;
}
