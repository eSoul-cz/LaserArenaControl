<?php

declare(strict_types=1);

namespace App\Install;

use App\Core\Info;
use App\Services\Http\CallLog;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * The logs of the HTTP clients written before they kept only what was called ({@see CallLog}) go with
 * the update, and the database's, their archives and the packed download too. Done once; a file that cannot be deleted is named and the next
 * start tries again.
 */
final class RemoveOldCallLogs implements InstallInterface
{
    use InstallPrints;

    public const string DONE = 'old_call_logs_removed';
    /** A daily log or its weekly archive of a client or of the database, or the download of all logs */
    private const string FILES = '~^(?:(?:guzzle|ligaApi|gotenberg|tournaments|db)-.*\.(?:log|zip)|logs\.zip)$~';

    public static function install(bool $fresh = false, ?OutputInterface $output = null): bool {
        if (Info::read(self::DONE) !== null) {
            return true;
        }
        $left = self::remove(LOG_DIR);
        if ($left === []) {
            Info::set(self::DONE, time());
        } else {
            self::printWarning('Old logs could not be deleted: ' . implode(', ', $left), $output);
        }

        return true;
    }

    /**
     * @return list<string> Files that are still there
     */
    public static function remove(string $logDir): array {
        $left = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($logDir, FilesystemIterator::SKIP_DOTS));
        /** @var SplFileInfo $file */
        foreach ($files as $path => $file) {
            if (preg_match(self::FILES, $file->getFilename()) === 1 && ! @unlink((string) $path)) {
                $left[] = (string) $path;
            }
        }

        return $left;
    }
}
