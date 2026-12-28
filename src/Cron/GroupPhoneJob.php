<?php

declare(strict_types=1);

namespace App\Cron;

use App\Groups\Application\PhoneJoin;
use Spiral\RoadRunner\Metrics\Metrics;

/**
 * Fetches what customers entered through a group's QR code. Without an open code it asks nothing and counts nothing: it
 * runs every few seconds.
 */
final readonly class GroupPhoneJob extends CronJob
{
    public function __construct(Metrics $metrics, private PhoneJoin $phones) {
        parent::__construct($metrics);
    }

    protected function metricLabel(): string {
        return 'group_phone';
    }

    protected function execute(): void {
        $this->phones->sync();
    }
}
