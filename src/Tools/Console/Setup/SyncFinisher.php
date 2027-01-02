<?php

declare(strict_types=1);

namespace App\Tools\Console\Setup;

use App\Models\System;

/**
 * What the setting up of a console does once its `sync` ended, whether a page still watches or not.
 *
 * Called inside the request that brought the program's reply (or a page's read of the run): it must not send a command
 * that waits for a reply.
 */
interface SyncFinisher
{
    public function finished(System $system, bool $written): void;
}
