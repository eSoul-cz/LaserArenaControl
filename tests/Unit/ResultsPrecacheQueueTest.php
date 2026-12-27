<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\ResultPrintService;
use App\Services\ResultsPrecacheService;
use Lsr\Roadrunner\Tasks\TaskProducer;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Redis;
use RuntimeException;

final class ResultsPrecacheQueueTest extends TestCase
{
    /** A stored game must not fail because the warm-up cannot be queued, also where even the log cannot be written. */
    #[Test]
    public function a_queue_that_is_down_is_no_error_also_when_it_cannot_be_logged(): void {
        $producer = $this->createStub(TaskProducer::class);
        $producer->method('dispatch')->willThrowException(new RuntimeException('No queue'));
        // A folder where the log file of today would be: nothing can be written to it
        $log = LOG_DIR . 'precache-' . date('Y-m-d') . '.log';
        $kept = is_file($log);
        if ($kept) {
            rename($log, $log . '.kept');
        }
        mkdir($log, 0o777, true);
        try {
            $service = new ResultsPrecacheService($this->createStub(Redis::class), $this->createStub(ResultPrintService::class), $producer, 'queue');

            self::assertFalse($service->prepareGamePrecache('code'));
        } finally {
            rmdir($log);
            if ($kept) {
                rename($log . '.kept', $log);
            }
        }
    }
}
