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

    public function __construct(bool $sessionGroups, UnifiedGamesSwitch $unified) {
        $this->enabled = $sessionGroups && $unified->enabled;
    }
}
