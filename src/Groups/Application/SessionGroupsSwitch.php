<?php

declare(strict_types=1);

namespace App\Groups\Application;

use App\Game\Application\UnifiedGamesSwitch;

/**
 * Whether the arena works with session groups (`LAC_SESSION_GROUPS`, only with the unified game tables). Off: no route,
 * query or screen changes.
 */
final readonly class SessionGroupsSwitch
{
    public bool $enabled;
    /** The variable itself, also while the unified tables are off: what the move to them (`games:cutover`) asks */
    public bool $wanted;

    public function __construct(bool $sessionGroups, UnifiedGamesSwitch $unified) {
        $this->wanted = $sessionGroups;
        $this->enabled = $sessionGroups && $unified->enabled;
    }
}
