<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Telemetry\Telemetry;
use App\Services\Http\CallLog;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\CurlFactory;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\HandlerStack;
use Lsr\Logging\Logger;
use SensitiveParameter;

class GuzzleFactory
{
    private Logger $logger;

    public function __construct() {
        $this->logger = Telemetry::logger(LOG_DIR, 'guzzle');
    }


    /** @param bool $log False for calls that repeat so often that the log is not to list them */
    public function makeClient(string $url, #[SensitiveParameter] string $apiKey, bool $log = true): Client {
        // Set handler to cUrl; {@see CallLog} is what is logged of a call
        $stack = new HandlerStack();
        $stack->setHandler(new CurlHandler(['handle_factory' => new CurlFactory(99)]));
        $stack->push(CallLog::middleware($log ? $this->logger : null));

        // Initialize client
        return new Client(
            [
                'handler'         => $stack,
                'base_uri' => trailingSlashIt($url) . 'api/',
                'timeout'         => 60.0, // 1 minute
                'allow_redirects' => true,
                'headers'         => [
                    'Accept'        => 'application/json',
                    'Authorization' => 'Bearer ' . $apiKey,
                ],
            ],
        );
    }
}
