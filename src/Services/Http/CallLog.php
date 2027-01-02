<?php

declare(strict_types=1);

namespace App\Services\Http;

use App\Core\Logging\CredentialMask;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UriInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * What the log keeps of a call of an HTTP client, for every client of the application: what was called, how it ended,
 * how long it took and how big the answer was. Nothing that was sent or received is written, but for the start of an
 * error's message, without credentials, e-mails and anything the request itself carried.
 */
final class CallLog
{
    private const int MESSAGE = 200;
    /** Of the answer to an error, as much as is read to find its message */
    private const int READ = 65536;
    /** Shorter values of a request are words a message may well use itself */
    private const int SHORTEST_VALUE = 4;
    private const string HIDDEN = '***';

    /**
     * For the handler stack of a Guzzle client. The message of a failed transfer holds the whole address, so the
     * exception is replaced by one that does not, also when nothing is logged.
     *
     * @return callable(callable): callable
     */
    public static function middleware(?LoggerInterface $logger): callable {
        return static fn (callable $handler): callable => static function (RequestInterface $request, array $options) use ($handler, $logger): PromiseInterface {
            $call = $request->getMethod() . ' ' . self::address($request->getUri());
            $started = hrtime(true);
            $took = static fn (): string => (int) round((hrtime(true) - $started) / 1e6) . ' ms';

            return $handler($request, $options)->then(
                static function (ResponseInterface $response) use ($request, $logger, $call, $took): ResponseInterface {
                    if ($logger !== null) {
                        $status = $response->getStatusCode();
                        $size = $response->getBody()->getSize() ?? '?';
                        $line = $call . ' ' . $status . ' ' . $took() . ' ' . $size . ' B';
                        if ($status < 400) {
                            $logger->info($line);
                        } else {
                            $logger->warning($line . ' ' . self::message(self::start($response), self::sent($request)));
                        }
                    }

                    return $response;
                },
                static function (mixed $reason) use ($request, $logger, $call, $took): PromiseInterface {
                    if ($reason instanceof Throwable) {
                        $reason = self::failure($reason, $request, $call);
                        $logger?->error($reason->getMessage() . ' ' . $took());
                    }

                    return Create::rejectionFor($reason);
                },
            );
        };
    }

    /** Without user information, and with the names of the query values only */
    public static function address(UriInterface $uri): string {
        $query = $uri->getQuery();
        if ($query !== '') {
            $query = implode('&', array_map(
                // A part without a value may be the value
                static fn (string $part): string => str_contains($part, '=')
                    ? strstr($part, '=', true) . '=' . self::HIDDEN
                    : self::HIDDEN,
                explode('&', $query),
            ));
        }

        return (string) $uri->withUserInfo('')->withQuery($query)->withFragment('');
    }

    /**
     * The start of what an error's answer says: its title and detail when it is JSON, the text otherwise.
     *
     * @param list<string> $sent Values of the request, which an answer may repeat
     */
    public static function message(string $answer, array $sent = []): string {
        $data = json_decode($answer, true);
        if (is_array($data)) {
            $answer = implode(' ', array_filter(
                [$data['title'] ?? null, $data['detail'] ?? null, $data['message'] ?? null, $data['error'] ?? null],
                is_string(...),
            ));
        } elseif (str_starts_with(ltrim($answer), '{') || str_starts_with(ltrim($answer), '[')) {
            // JSON too long to be read whole: which part of it is the message cannot be told
            return '';
        }
        // As sent and as an address or a form writes it; the longest first, a shorter value may be a part of it
        $sent = [...$sent, ...array_map(urlencode(...), $sent)];
        usort($sent, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        $answer = str_replace($sent, self::HIDDEN, mb_scrub(strip_tags($answer)));
        // What is left encoded (an e-mail the request did not carry) is read plain
        $answer = str_replace($sent, self::HIDDEN, mb_scrub(rawurldecode($answer)));
        $answer = preg_replace(
            [
                // E-mail addresses
                '~[^\s@"\'<>(),;:]+@[^\s@"\'<>(),;:]+\.[^\s@"\'<>(),;:.]+~u',
                // Long runs with a digit: keys and tokens
                '~(?=[A-Za-z_+/=.-]*\d)[A-Za-z0-9_+/=.-]{20,}~',
                '~\s+~u',
            ],
            [self::HIDDEN, self::HIDDEN, ' '],
            CredentialMask::mask($answer),
        ) ?? '';

        return mb_substr(trim($answer), 0, self::MESSAGE);
    }

    private static function failure(Throwable $e, RequestInterface $request, string $call): Throwable {
        if ( ! $e instanceof ConnectException && ! $e instanceof RequestException) {
            return $e;
        }
        $errno = $e->getHandlerContext()['errno'] ?? null;
        $context = $errno === null ? [] : ['errno' => $errno];
        $message = 'Request failed: ' . $call . ($errno === null ? '' : ' (cURL error ' . $errno . ')');

        return $e instanceof ConnectException
            ? new ConnectException($message, $request, null, $context)
            : new RequestException($message, $request, $e->getResponse(), null, $context);
    }

    /** The beginning of the answer; the body is left at its start for whoever reads it next */
    private static function start(ResponseInterface $response): string {
        $body = $response->getBody();
        if ( ! $body->isSeekable()) {
            return '';
        }
        $body->rewind();
        $start = $body->read(self::READ);
        $body->rewind();

        return $start;
    }

    /**
     * The values a request carried: its credential, the query and a JSON or form body.
     *
     * @return list<string>
     */
    private static function sent(RequestInterface $request): array {
        $values = [(string) preg_replace('~^\w+\s+~', '', $request->getHeaderLine('Authorization'))];
        parse_str($request->getUri()->getQuery(), $query);
        $data = [$query];
        $type = $request->getHeaderLine('Content-Type');
        if (str_starts_with($type, 'application/json')) {
            $data[] = json_decode((string) $request->getBody(), true);
        } elseif (str_starts_with($type, 'application/x-www-form-urlencoded')) {
            parse_str((string) $request->getBody(), $form);
            $data[] = $form;
        }
        array_walk_recursive($data, static function (mixed $value) use (&$values): void {
            if (is_string($value)) {
                $values[] = $value;
            }
        });

        return array_values(array_filter($values, static fn (string $value): bool => strlen($value) >= self::SHORTEST_VALUE));
    }
}
