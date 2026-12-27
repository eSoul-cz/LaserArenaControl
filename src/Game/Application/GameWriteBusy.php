<?php

declare(strict_types=1);

namespace App\Game\Application;

use RuntimeException;

/** Another write of games held them for too long; nothing was written */
final class GameWriteBusy extends RuntimeException
{
}
