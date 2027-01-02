<?php

declare(strict_types=1);

namespace App\Agent\Commands;

/**
 * One command for the agent. `params` are the fields of the message besides `type` and `id` (`mode`, for a load the
 * game file the console is to read, `settings` of a style, the `styles` of a sync).
 */
final readonly class AgentCommand
{
    /**
     * @param array<string, mixed> $params
     */
    public function __construct(
        public string           $id,
        public AgentCommandType $type,
        public array            $params = [],
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toMessage(): array {
        return ['type' => $this->type->value, 'id' => $this->id] + $this->params;
    }
}
