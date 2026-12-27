<?php

declare(strict_types=1);

/*
 * Makes a school (32 people, 6 teams, 9 games) and a birthday (8 people, 2 teams, 2 games) in the development database,
 * to try the drawer of the groups. Needs LAC_UNIFIED_GAMES and LAC_SESSION_GROUPS on. Never run it on an arena.
 *
 * Usage: LAC_UNIFIED_GAMES=true LAC_SESSION_GROUPS=true php tests/bin/session-groups-demo.php
 */

use App\Groups\Application\SessionGroupsSwitch;
use Lsr\Core\App;
use Tests\Support\SessionGroupWorld;

// As bin/console starts the application
define('ROOT', dirname(__DIR__, 2) . '/');
const INDEX = false;
require_once ROOT . 'include/load.php';

if (App::getServiceByType(SessionGroupsSwitch::class)?->enabled !== true) {
    fwrite(STDERR, "Turn LAC_UNIFIED_GAMES and LAC_SESSION_GROUPS on first.\n");
    exit(1);
}

printf("School: group %d\n", SessionGroupWorld::school());
printf("Birthday: group %d\n", SessionGroupWorld::birthday());
