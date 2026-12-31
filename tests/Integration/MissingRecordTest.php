<?php

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Tests\Support\DisposableDatabase;
use Tests\Support\DrivesHttpWorker;
use Tests\Support\RecordingLogger;

/**
 * An address that names a record the database does not have is not there, it is not a fault of the application.
 *
 * Needs an installed database made for tests and Redis; run with `composer test:integration`.
 */
final class MissingRecordTest extends TestCase
{
    use DisposableDatabase;
    use DrivesHttpWorker;

    #[Test]
    public function a_record_named_by_an_address_and_not_stored_answers_404(): void {
        $this->requireDisposableDatabase();
        // The worker takes what is printed into a buffer of its own
        $level = ob_get_level();
        $responses = [];
        $logger = new RecordingLogger();
        $worker = $this->httpWorker($responses, $logger);
        try {
            $request = $this->workerRequest('GET', '/api/pricegroups/999999')->withHeader('Accept', 'application/json');
            $worker->handleRequest($request);
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }

        self::assertSame([404], array_map(static fn (ResponseInterface $response): int => $response->getStatusCode(), $responses));
        self::assertSame([], $logger->records);
    }
}
