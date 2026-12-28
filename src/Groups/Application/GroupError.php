<?php

declare(strict_types=1);

namespace App\Groups\Application;

use RuntimeException;

/**
 * Why a change of a group is not made: the HTTP status, a machine readable reason and what it names.
 */
final class GroupError extends RuntimeException
{
    /**
     * @param array<string,mixed> $data
     */
    private function __construct(
        public readonly int $status,
        public readonly string $reason,
        string $message,
        public readonly array $data = [],
    ) {
        parent::__construct($message);
    }

    public static function notFound(): self {
        return new self(404, 'not-found', lang('Nenalezeno', context: 'groups'));
    }

    /** A tablet that is not let in */
    public static function access(string $reason, string $message): self {
        return new self(401, $reason, $message);
    }

    /**
     * @param array<string,mixed> $data
     */
    public static function conflict(string $reason, string $message, array $data = []): self {
        return new self(409, $reason, $message, $data);
    }

    public static function invalid(string $message): self {
        return new self(422, 'invalid', $message);
    }

    /** The same refusal naming only these: what it says to somebody who must not get the rest */
    public function only(string ...$keys): self {
        return new self($this->status, $this->reason, $this->getMessage(), array_intersect_key($this->data, array_flip($keys)));
    }
}
