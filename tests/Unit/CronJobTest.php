<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Cron\CronJob;
use App\Cron\GamesSyncJob;
use App\GameModels\Game\PrintStyle;
use App\GameModels\StaticCache;
use DateTimeImmutable;
use Lsr\Scheduler\SchedulerJobContext;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Spiral\RoadRunner\Metrics\Metrics;
use stdClass;

final class CronJobTest extends TestCase
{
    #[Test]
    public function a_failing_job_is_logged_counted_and_does_not_stop_the_scheduler(): void {
        $message = 'cron job failure ' . uniqid('', true);
        $metrics = $this->createMock(Metrics::class);
        $metrics->expects(self::once())->method('add')->with('cron_job_error', 1, ['test_job']);
        $job = new readonly class ($metrics, $message) extends CronJob {
            public function __construct(Metrics $metrics, private string $message) {
                parent::__construct($metrics);
            }

            protected function metricLabel(): string {
                return 'test_job';
            }

            protected function execute(): void {
                throw new RuntimeException($this->message);
            }
        };

        $job->run(new SchedulerJobContext('failing', new DateTimeImmutable(), null));

        self::assertStringContainsString($message, (string) file_get_contents(LOG_DIR . 'cron-' . date('Y-m-d') . '.log'));
    }

    #[Test]
    public function a_metrics_failure_while_counting_the_error_does_not_stop_the_scheduler(): void {
        $metrics = $this->createStub(Metrics::class);
        $metrics->method('add')->willThrowException(new RuntimeException('metrics down'));
        $job = new readonly class ($metrics) extends CronJob {
            protected function metricLabel(): string {
                return 'test_job';
            }

            protected function execute(): void {
                throw new RuntimeException('job failed');
            }
        };

        $job->run(new SchedulerJobContext('failing', new DateTimeImmutable(), null));

        $log = (string) file_get_contents(LOG_DIR . 'cron-' . date('Y-m-d') . '.log');
        self::assertStringContainsString('metrics down', $log);
    }

    #[Test]
    public function a_failed_games_sync_leaves_no_output_buffer_open(): void {
        $counted = [];
        $metrics = $this->createStub(Metrics::class);
        $metrics->method('add')->willReturnCallback(static function (string $name) use (&$counted): void {
            $counted[] = $name;
        });
        $level = ob_get_level();

        // Without a database the sync fails; the scheduler lives on and must not collect buffers.
        new GamesSyncJob($metrics)->run(new SchedulerJobContext('sync', new DateTimeImmutable(), null));

        $left = ob_get_level() - $level;
        while (ob_get_level() > $level) {
            ob_end_clean();
        }
        self::assertContains('cron_job_error', $counted);
        self::assertSame(0, $left);
    }

    #[Test]
    public function a_job_that_succeeds_counts_no_error(): void {
        $metrics = $this->createMock(Metrics::class);
        $metrics->expects(self::never())->method('add');
        $job = new readonly class ($metrics) extends CronJob {
            protected function metricLabel(): string {
                return 'test_job';
            }

            protected function execute(): void {
            }
        };

        $job->run(new SchedulerJobContext('fine', new DateTimeImmutable(), null));
    }
    #[Test]
    public function a_job_starts_without_what_the_run_before_kept_of_the_game_models(): void {
        $seen = new stdClass();
        $job = new readonly class ($this->createStub(Metrics::class), $seen) extends CronJob {
            public function __construct(Metrics $metrics, private stdClass $seen) {
                parent::__construct($metrics);
            }

            protected function metricLabel(): string {
                return 'statics';
            }

            protected function execute(): void {
                $this->seen->kept = PrintStyle::$gotVars;
            }
        };
        PrintStyle::$gotVars = true;
        try {
            $job->run(new SchedulerJobContext('statics', new DateTimeImmutable(), null));

            self::assertFalse($seen->kept, 'The job saw what an earlier run kept.');
        } finally {
            StaticCache::clear();
        }
    }
}
