<?php

declare(strict_types=1);

namespace App\Agent\Commands;

/**
 * The commands LAC sends to the agent (`docs/protocol.md` of lac-agent): `LMXController`'s, `update`, the switch of who
 * drives, and the stop, start and preparation of the console program, which a person confirmed.
 */
enum AgentCommandType: string
{
    case LOAD = 'load';
    case LOAD_START = 'loadStart';
    case START = 'start';
    case END = 'end';
    case STATUS = 'status';
    case RETRY_DOWNLOAD = 'retryDownload';
    case CANCEL_DOWNLOAD = 'cancelDownload';
    case UPDATE = 'update';
    case TAKE_CONTROL = 'takeControl';
    case RELEASE_CONTROL = 'releaseControl';
    case CONSOLE_STOP = 'consoleStop';
    case CONSOLE_START = 'consoleStart';
    case CONSOLE_RESTART = 'consoleRestart';
    case PREPARE_MODES = 'prepareModes';

    /**
     * How long LAC waits for the reply: the old defaults of `LMXController` (30 s, 3 s for the status).
     */
    public function timeoutSeconds(): int {
        return $this === self::STATUS ? 3 : 30;
    }
}
