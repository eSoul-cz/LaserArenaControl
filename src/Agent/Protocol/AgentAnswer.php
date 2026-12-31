<?php

declare(strict_types=1);

namespace App\Agent\Protocol;

/**
 * What LAC answers one request of an agent with.
 */
final readonly class AgentAnswer
{
    /**
     * @param list<array<string, mixed>> $messages
     * @param bool $ofOtherProgram The request is of a program whose session another one has taken over: it gets these
     *                             messages only, no command of the session, and is no sign of life
     */
    public function __construct(public array $messages, public bool $ofOtherProgram = false) {
    }
}
