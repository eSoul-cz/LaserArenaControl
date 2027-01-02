<?php

declare(strict_types=1);

namespace App\Cli\Commands\Modes;

use App\Models\System;
use App\Models\SystemType;
use InvalidArgumentException;
use Symfony\Component\Console\Input\InputInterface;

/**
 * The console a command of the modes works with: `--system`, else the only active EVO-6 system.
 */
trait EvoSixSystem
{
    private static function system(InputInterface $input): System {
        $id = $input->getOption('system');
        if ($id !== null) {
            $system = System::get((int) $id);
            if ($system->type !== SystemType::EVO6) {
                throw new InvalidArgumentException('The system ' . $id . ' is not EVO-6.');
            }

            return $system;
        }
        $systems = array_values(array_filter(System::getForType(SystemType::EVO6, false), static fn (System $system): bool => $system->active));
        if (count($systems) !== 1) {
            throw new InvalidArgumentException(count($systems) === 0 ? 'There is no active EVO-6 system.' : 'There are several EVO-6 systems; name one with --system.');
        }

        return $systems[0];
    }
}
