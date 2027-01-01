<?php

declare(strict_types=1);

namespace App\Install;

use App\Core\Info;
use App\Groups\Infrastructure\GroupSyncRepository;
use Exception;
use Lsr\Core\App;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * The session groups there are when LAC starts to send groups to LaserLiga are not sent: only those that change from
 * then on, so no history goes up at once. Done once.
 */
final class MarkGroupsSent implements InstallInterface
{
    use InstallPrints;

    public const string DONE = 'session_groups_sent_since';

    public static function install(bool $fresh = false, ?OutputInterface $output = null): bool {
        try {
            if (Info::read(self::DONE) === null) {
                $states = App::getServiceByType(GroupSyncRepository::class);
                assert($states !== null);
                $states->markAllSent();
                Info::set(self::DONE, time());
            }
        } catch (Exception $e) {
            self::printException($e, $output);
            return false;
        }

        return true;
    }
}
