<?php

declare(strict_types=1);

namespace App\Install;

use App\Groups\Infrastructure\GroupRepository;
use Dibi\Exception;
use Lsr\Core\App;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Groups whose results a version without an end of the hiding hid, before this update or after going back to it: theirs
 * ends at the first 5:00 after the update, so the update itself uncovers nothing, at whatever time of day it comes. A
 * later start of the arena moves no end.
 */
final class EndGroupHiding implements InstallInterface
{
    use InstallPrints;

    public static function install(bool $fresh = false, ?OutputInterface $output = null): bool {
        try {
            $repository = App::getServiceByType(GroupRepository::class);
            assert($repository !== null);
            $repository->takeOverHidings();
        } catch (Exception $e) {
            self::printException($e, $output);
            return false;
        }

        return true;
    }
}
