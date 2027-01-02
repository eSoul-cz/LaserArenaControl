<?php

declare(strict_types=1);

namespace App\Tools\Console\Setup;

/**
 * One command for the console that nobody waits for in a request: a load with `settings` (or one behind another write),
 * a `prepare`, a `sync`. The page follows it by its state, also after a reload and after a restart of LAC.
 */
final class SetupRun
{
    public const string LOAD = 'load';
    public const string LOAD_START = 'loadStart';
    public const string PREPARE = 'prepare';
    public const string SYNC = 'sync';

    /** Waits for the write under way; nothing was sent yet */
    public const string WAITING = 'waiting';
    /** Sent, no reply yet */
    public const string WRITING = 'writing';
    public const string DONE = 'done';
    public const string FAILED = 'failed';

    public string $state = self::WAITING;
    /** A load of today's way: its request sends it and waits, no page follows it */
    public bool $held = false;
    public ?string $commandId = null;
    /** Unix time: no reply by then counts as `unconfirmed` */
    public int $deadline = 0;
    /** `written`, `notWritten` or `unconfirmed`; null while not known and for a load without settings */
    public ?string $settings = null;
    /** For the staff */
    public ?string $message = null;
    /** What the program said */
    public ?string $detail = null;
    /** @var array<string, mixed>|null */
    public ?array $fallback = null;

    /**
     * @param string               $title  Style of the load or the prepare
     * @param bool                 $writes The command writes a style: its reply says what became of it
     * @param array<string, mixed> $params Fields of the command; dropped once it is sent
     * @param array<string, mixed> $setup  `meta.setup` of the game, for the fallback of a load
     */
    public function __construct(
        public string $id,
        public string $kind,
        public string $title,
        public int    $requestedAt,
        public bool   $writes = true,
        public array  $params = [],
        public array  $setup = [],
    ) {
    }

    public function isLoad(): bool {
        return $this->kind === self::LOAD || $this->kind === self::LOAD_START;
    }

    /**
     * What the page gets.
     *
     * @return array{id: string, kind: string, state: string, title: string, settings: ?string, message: ?string, detail: ?string, fallback: ?array<string, mixed>, startedAt: int, deadline: int}
     */
    public function view(): array {
        return [
            'id'        => $this->id,
            'kind'      => $this->kind,
            'state'     => $this->state,
            'title'     => $this->title,
            'settings'  => $this->settings,
            'message'   => $this->message,
            'detail'    => $this->detail,
            'fallback'  => $this->fallback,
            'startedAt' => $this->requestedAt,
            'deadline'  => $this->deadline,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array {
        return get_object_vars($this);
    }

    /**
     * @param array<string, mixed> $data Of {@see self::toArray()}
     */
    public static function fromArray(array $data): self {
        /** @var array{id: string, kind: string, title: string, requestedAt: int, writes: bool, params: array<string, mixed>, setup: array<string, mixed>, state: string, commandId: ?string, held: bool, deadline: int, settings: ?string, message: ?string, detail: ?string, fallback: ?array<string, mixed>} $data */
        $run = new self($data['id'], $data['kind'], $data['title'], $data['requestedAt'], $data['writes'], $data['params'], $data['setup']);
        $run->state = $data['state'];
        $run->held = $data['held'];
        $run->commandId = $data['commandId'];
        $run->deadline = $data['deadline'];
        $run->settings = $data['settings'];
        $run->message = $data['message'];
        $run->detail = $data['detail'];
        $run->fallback = $data['fallback'];

        return $run;
    }
}
