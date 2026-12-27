<?php

declare(strict_types=1);

namespace App\Install;

use App\Core\App;
use App\Game\Application\Cutover\CutoverBaseline;
use App\Game\Application\Cutover\CutoverState;
use App\Game\Application\UnifiedGamesSwitch;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * What the move to the unified game tables and the way back have to know of an application that starts, before it serves
 * a request or imports a file: the installer runs at every start.
 */
final class CutoverTracking implements InstallInterface
{
    use InstallPrints;

    /**
     * With the switch off the old code writes the legacy tables from now on; with it on, what it wrote is compared.
     * The first step of the installer, so that a later failing one does not leave it out.
     */
    public static function install(bool $fresh = false, ?OutputInterface $output = null): bool {
        $unified = App::getServiceByType(UnifiedGamesSwitch::class);
        $state = App::getServiceByType(CutoverState::class);
        $baseline = App::getServiceByType(CutoverBaseline::class);
        assert($unified instanceof UnifiedGamesSwitch && $state instanceof CutoverState && $baseline instanceof CutoverBaseline);
        try {
            $baseline->noteEarlierUse();
            $unified->enabled ? $state->verified() : $state->switchedOff();
        } catch (Throwable $e) {
            self::printError('Checking the move of the games failed: ' . $e->getMessage(), $output);
            return false;
        }

        return true;
    }

    /** The last step, on the finished schema: the copy of the old database as it arrived, taken once. */
    public static function takeCopy(?OutputInterface $output = null): bool {
        $baseline = App::getServiceByType(CutoverBaseline::class);
        $state = App::getServiceByType(CutoverState::class);
        assert($baseline instanceof CutoverBaseline && $state instanceof CutoverState);
        try {
            $state->installed();
            $baseline->captureCopy();
        } catch (Throwable $e) {
            self::printError('Remembering the copy of the old database failed: ' . $e->getMessage(), $output);
            return false;
        }

        return true;
    }
}
