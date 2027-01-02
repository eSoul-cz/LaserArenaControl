<?php

declare(strict_types=1);

namespace App\Agent\Update;

/**
 * What the settings say about the version of one system's program.
 */
final readonly class ProgramUpdateView
{
    /** No version belongs to this LAC yet */
    public const string UNPINNED = 'unpinned';
    /** The program has not connected yet */
    public const string UNKNOWN = 'unknown';
    public const string CURRENT = 'current';
    /** The program does not update itself */
    public const string UNSUPPORTED = 'unsupported';
    /** LAC does not hold an intact file of its version */
    public const string MISSING = 'missing';
    public const string FAILED = 'failed';
    public const string OFFLINE = 'offline';
    public const string UPDATING = 'updating';
    public const string WAITING = 'waiting';

    /** Why it waits */
    public const string WAIT_CONFLICT = 'conflict';
    public const string WAIT_CONSOLE = 'console';
    public const string WAIT_GAME = 'game';
    public const string WAIT_RESULTS = 'results';
    public const string WAIT_EVENING = 'evening';
    public const string WAIT_SOON = 'soon';

    /**
     * @param string|null $reason Why it waits (`WAIT_*`) or failed ({@see ProgramUpdate})
     * @param string|null $detail Of a failure, what the program said
     */
    public function __construct(
        public string  $state,
        public ?string $belonging = null,
        public ?string $running = null,
        public ?string $reason = null,
        public ?string $detail = null,
    ) {
    }

    /**
     * Whether it may change without anybody doing anything, so that the page keeps asking.
     */
    public function isPending(): bool {
        return in_array($this->state, [self::WAITING, self::UPDATING, self::OFFLINE], true);
    }
}
