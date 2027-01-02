<?php

declare(strict_types=1);

namespace App\Agent\Commands;

/**
 * Hears every `reply` of an agent, for the commands nobody waits for ({@see AgentCommandService::post()}).
 */
interface AgentReplyListener
{
    public function reply(int $systemId, AgentReply $reply): void;
}
