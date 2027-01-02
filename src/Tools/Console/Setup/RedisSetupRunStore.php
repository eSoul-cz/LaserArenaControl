<?php

declare(strict_types=1);

namespace App\Tools\Console\Setup;

use Closure;
use JsonException;
use Redis;
use RuntimeException;

/**
 * In Redis, so that a run outlives the request that started it, a restart of LAC and the worker that started it.
 */
final readonly class RedisSetupRunStore implements SetupRunStore
{
    /** The page shows a run's outcome after a reload; nobody wants yesterday's */
    private const int TTL_SECONDS = 3600;
    /** The change is a few queries and one push; a worker that dies in it frees the lock by itself */
    private const int LOCK_MILLISECONDS = 10000;

    public function __construct(
        private Redis  $redis,
        private string $prefix = 'lac:console:setup:',
    ) {
    }

    public function update(int $systemId, Closure $change): mixed {
        $key = $this->prefix . $systemId;
        $lock = $key . ':lock';
        $token = bin2hex(random_bytes(8));
        $until = microtime(true) + self::LOCK_MILLISECONDS / 1000;
        while ($this->redis->set($lock, $token, ['nx', 'px' => self::LOCK_MILLISECONDS]) !== true) {
            if (microtime(true) > $until) {
                throw new RuntimeException('The console setup of the system stayed locked.');
            }
            usleep(20000);
        }
        try {
            $slot = $this->read($key);
            $result = $change($slot);
            if ($slot->current === null && $slot->next === null) {
                $this->redis->del($key);
            } else {
                $this->redis->setex($key, self::TTL_SECONDS, json_encode($slot->toArray(), JSON_THROW_ON_ERROR));
            }

            return $result;
        } finally {
            // Only its own: a lock that ran out meanwhile is someone else's
            $this->redis->eval("if redis.call('get', KEYS[1]) == ARGV[1] then return redis.call('del', KEYS[1]) end return 0", [$lock, $token], 1);
        }
    }

    private function read(string $key): SetupSlot {
        $data = $this->redis->get($key);
        if ( ! is_string($data)) {
            return new SetupSlot();
        }
        try {
            /** @var array<string, mixed> $decoded */
            $decoded = json_decode($data, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return new SetupSlot();
        }

        return SetupSlot::fromArray($decoded);
    }
}
