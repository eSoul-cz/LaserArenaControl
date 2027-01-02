<?php

declare(strict_types=1);

namespace App\Agent\Commands;

/**
 * The agent's `reply` to a command: every command gets exactly one.
 */
final readonly class AgentReply
{
    public const array STATUSES = ['STANDBY', 'ARMED', 'PLAYING', 'DOWNLOAD', 'UNKNOWN'];
    /** What became of the style of a command that carried `settings`, and of a `sync` */
    public const array SETTINGS = ['written', 'notWritten', 'unconfirmed'];
    /** The program refuses to send a larger one (200 KiB); base64 of it, with room to spare */
    private const int MAX_EXPORT_BYTES = 400000;

    /**
     * @param string|null $code `busy`, `unsupported`, `console`, `timeout`, `internal`, `invalid`: set when `ok` is false
     * @param string|null $status The console status (`STANDBY`, `ARMED`, `PLAYING`, `DOWNLOAD`, `UNKNOWN`)
     * @param string|null $settings One of {@see self::SETTINGS}; null when the reply does not say
     * @param array{format: string, encoding: string, data: string}|null $export The console's styles (`styles`)
     */
    public function __construct(
        public string  $id,
        public bool    $ok,
        public ?string $code = null,
        public ?string $message = null,
        public ?string $status = null,
        public ?string $settings = null,
        public ?array  $export = null,
    ) {
    }

    /**
     * @param array<string, mixed> $message A `reply` message
     */
    public static function fromMessage(array $message): ?self {
        $id = $message['id'] ?? null;
        $ok = $message['ok'] ?? null;
        if ( ! is_string($id) || $id === '' || strlen($id) > 64 || ! is_bool($ok)) {
            return null;
        }
        $text = static fn (mixed $value): ?string => is_string($value) && $value !== '' ? mb_substr($value, 0, 300) : null;
        $status = $message['status'] ?? null;
        $settings = $message['settings'] ?? null;

        return new self(
            $id,
            $ok,
            $text($message['code'] ?? null),
            $text($message['message'] ?? null),
            is_string($status) && in_array($status, self::STATUSES, true) ? $status : null,
            is_string($settings) && in_array($settings, self::SETTINGS, true) ? $settings : null,
            self::export($message['export'] ?? null),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array {
        return [
            'id'       => $this->id,
            'ok'       => $this->ok,
            'code'     => $this->code,
            'message'  => $this->message,
            'status'   => $this->status,
            'settings' => $this->settings,
            'export'   => $this->export,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): ?self {
        return self::fromMessage($data);
    }

    /**
     * @return array{format: string, encoding: string, data: string}|null
     */
    private static function export(mixed $export): ?array {
        if ( ! is_array($export)) {
            return null;
        }
        $format = $export['format'] ?? null;
        $encoding = $export['encoding'] ?? null;
        $data = $export['data'] ?? null;
        if ( ! is_string($format) || ! is_string($encoding) || ! is_string($data) || strlen($data) > self::MAX_EXPORT_BYTES) {
            return null;
        }

        return ['format' => $format, 'encoding' => $encoding, 'data' => $data];
    }

    /**
     * The text `GameControl` shows for a failed command (`LMXController` answered with the console's own text).
     */
    public function failureText(): string {
        return trim(($this->code ?? 'error') . ($this->message === null ? '' : ': ' . $this->message));
    }
}
