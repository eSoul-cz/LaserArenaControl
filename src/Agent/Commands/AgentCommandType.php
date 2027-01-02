<?php

declare(strict_types=1);

namespace App\Agent\Commands;

/**
 * The commands LAC sends to the agent (`docs/protocol.md` of lac-agent). The set is LAC's `LMXController` plus `update`,
 * the automatic game modes (`prepare`, `styles`, `sync`) and the stopping and starting of the console.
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
    case PREPARE = 'prepare';
    case STYLES = 'styles';
    case SYNC = 'sync';
    case CONSOLE_STOP = 'consoleStop';
    case CONSOLE_START = 'consoleStart';

    /**
     * How long LAC waits for the reply: the old defaults of `LMXController` (30 s, 3 s for the status), and the times of
     * the automatic game modes ("Sizes and times").
     *
     * @param bool $withSettings The command carries the `settings` of a style
     */
    public function timeoutSeconds(bool $withSettings = false): int {
        return match ($this) {
            self::STATUS  => 3,
            self::STYLES  => 15,
            self::PREPARE => 50,
            self::SYNC    => 65,
            self::LOAD, self::LOAD_START => $withSettings ? 50 : 30,
            default       => 30,
        };
    }
}
