<?php

declare(strict_types=1);

namespace App\Agent\Update;

/**
 * Where one console PC stands on its way to the version that belongs to this LAC. Kept only while it runs another one;
 * all times are Unix times of LAC's clock.
 */
final class ProgramUpdate
{
    /** Failures: why the program is not asked again until LAC's version changes or a person asks. */
    public const string ROLLED_BACK = 'rolledBack';
    public const string NOT_INSTALLED = 'notInstalled';
    public const string NO_ANSWER = 'noAnswer';
    public const string ERROR = 'error';
    public const string UNSUPPORTED = 'unsupported';

    public function __construct(
        /** The version of this LAC the record is about */
        public string  $version,
        /** The run of the program it was last seen in */
        public string  $run,
        /** Since when this run has been seen behind: a game after it puts the update off to a long quiet */
        public int     $since,
        /** The last `state` looked at */
        public int     $seenAt = 0,
        /** Since when the console has stood by with nothing waiting */
        public ?int    $quietSince = null,
        /** The last game seen on the console since `since` */
        public ?int    $busyAt = null,
        /** The command `update` without a reply yet */
        public ?string $askId = null,
        public ?int    $askedAt = null,
        public int     $unanswered = 0,
        /** When the program took the file */
        public ?int    $servedAt = null,
        public ?string $failure = null,
        /** What the program or LAC said of the failure */
        public ?string $detail = null,
        /** A person asked for another try: no wait for a long quiet, and a rolled back version is allowed again */
        public bool    $retry = false,
    ) {
    }

    public function fail(string $failure, ?string $detail = null): void {
        $this->failure = $failure;
        $this->detail = $detail;
        $this->retry = false;
        $this->askId = null;
        $this->servedAt = null;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array {
        return get_object_vars($this);
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self {
        $time = static fn (string $key): ?int => isset($data[$key]) ? (int) $data[$key] : null;
        $text = static fn (string $key): ?string => isset($data[$key]) ? (string) $data[$key] : null;
        return new self(
            (string) ($data['version'] ?? ''),
            (string) ($data['run'] ?? ''),
            (int) ($data['since'] ?? 0),
            (int) ($data['seenAt'] ?? 0),
            $time('quietSince'),
            $time('busyAt'),
            $text('askId'),
            $time('askedAt'),
            (int) ($data['unanswered'] ?? 0),
            $time('servedAt'),
            $text('failure'),
            $text('detail'),
            (bool) ($data['retry'] ?? false),
        );
    }
}
