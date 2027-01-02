<?php

declare(strict_types=1);

namespace App\Tools\Console;

use App\Agent\AgentStatusReader;
use App\Agent\Commands\AgentCommandService;
use App\Agent\Commands\AgentCommandType;
use App\Agent\Commands\AgentReply;
use App\Models\System;
use App\Tools\LMXController;

/**
 * The control path through the PC agent (LAC-34): the generic commands of `docs/protocol.md`.
 *
 * A load carries the profile name (`mode`), the content of the game file LAC wrote for it (`0000.game`, base64 in
 * `game`), so the agent need not reach LAC's share, and the `settings` of an automatic load ({@see StyleSettingsFile}).
 * A load with settings is not waited for here: {@see Setup\ConsoleSetups} sends it.
 */
readonly class AgentConsoleGateway implements ConsoleGateway
{
    public function __construct(
        private System            $system,
        private AgentCommandService $commands,
        private AgentStatusReader $status,
        private GameLoadFileReader $loadFile,
    ) {
    }

    public function status(): string {
        // The agent reports its console state with every heartbeat: no round trip when that is fresh.
        $state = $this->status->freshConsoleState((int) $this->system->id);
        if ($state !== null) {
            return $state;
        }

        $reply = $this->send(AgentCommandType::STATUS);
        return $reply->ok ? ($reply->status ?? 'UNKNOWN') : $reply->failureText();
    }

    public function load(string $mode): string {
        return $this->answer($this->send(AgentCommandType::LOAD, $this->loadParams($mode)));
    }

    public function loadStart(string $mode): string {
        return $this->answer($this->send(AgentCommandType::LOAD_START, $this->loadParams($mode)));
    }

    public function start(): string {
        return $this->answer($this->send(AgentCommandType::START));
    }

    public function end(): string {
        return $this->answer($this->send(AgentCommandType::END));
    }

    public function retryDownload(): string {
        return $this->answer($this->send(AgentCommandType::RETRY_DOWNLOAD));
    }

    public function cancelDownload(): string {
        return $this->answer($this->send(AgentCommandType::CANCEL_DOWNLOAD));
    }

    /**
     * @param array<string, mixed> $params
     */
    private function send(AgentCommandType $type, array $params = []): AgentReply {
        return $this->commands->send((int) $this->system->id, $type, $params);
    }

    private function answer(AgentReply $reply): string {
        return $reply->ok ? LMXController::OK_MESSAGE : $reply->failureText();
    }

    /**
     * The fields of a load: the style, the load file and, when the last load wrote them for this style, its `settings`.
     *
     * @return array<string, mixed>
     */
    public function loadParams(string $mode): array {
        $params = ['mode' => $mode];
        $content = $this->loadFile->read($this->system);
        if ($content !== null) {
            $params['gameFile'] = '0000.game';
            $params['game'] = base64_encode($content);
        }
        $settings = StyleSettingsFile::read($this->system, $mode);
        if ($settings !== null) {
            $params['settings'] = $settings['settings'];
        }
        return $params;
    }
}
