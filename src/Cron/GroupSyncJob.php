<?php

declare(strict_types=1);

namespace App\Cron;

use App\Groups\Application\GroupSync;
use Spiral\RoadRunner\Metrics\Metrics;

/**
 * Sends the changed session groups to LaserLiga. Does nothing while the groups are off or nothing changed.
 */
final readonly class GroupSyncJob extends CronJob
{
    public function __construct(Metrics $metrics, private GroupSync $groups) {
        parent::__construct($metrics);
    }

    protected function metricLabel(): string {
        return 'group_sync';
    }

    protected function execute(): void {
        $this->groups->sync();
    }
}
