<?php

declare(strict_types=1);

namespace App\Tools\Console\Setup;

use App\Agent\AgentStatusReader;
use App\Models\System;
use App\Modes\SystemModes;
use App\Tools\GameLoading\Setup\LoadSetup;
use App\Tools\GameLoading\Setup\SetupRefused;

/**
 * `prepare`: writes the next game's working style while the console stands by, so that its load finds nothing to write.
 * It only ever saves time: the load sends the whole settings again.
 */
final readonly class ConsolePreparer
{
    public function __construct(
        private LoadSetup         $setup,
        private SystemModes       $modes,
        private AgentStatusReader $status,
        private ConsoleSetups     $setups,
    ) {
    }

    /**
     * @param array<string, mixed> $data The body of a load of the next game
     *
     * @return array{prepared: bool, why: ?string, console: ?array<string, mixed>} `prepared`: the console was asked to
     *                  write it; `why` not: why automatic modes are unavailable, `notModeGame`, `notReady` (the console
     *                  does not stand by), `busy` (a write is under way), `notWritten`
     */
    public function prepare(System $system, array $data): array {
        $why = $this->modes->automaticUnavailable($system);
        if ($why === null) {
            try {
                $setup = $this->setup->forLoad($system, $data);
            } catch (SetupRefused) {
                // The program went away since it was asked above
                return ['prepared' => false, 'why' => $this->modes->automaticUnavailable($system), 'console' => null];
            }
            if ($setup?->settings === null) {
                $why = 'notModeGame';
            } elseif ($this->status->freshConsoleState((int) $system->id) !== 'STANDBY') {
                // Never during a game, nor over a loaded one
                $why = 'notReady';
            } else {
                $run = $this->setups->start($system, $this->setups->newRun(
                    SetupRun::PREPARE,
                    $setup->title,
                    params: ['mode' => $setup->title, 'settings' => $setup->settings],
                ));
                if ($run === null) {
                    $why = 'busy';
                } elseif ($run->state === SetupRun::FAILED) {
                    return ['prepared' => false, 'why' => $run->settings, 'console' => $run->view()];
                } else {
                    return ['prepared' => true, 'why' => null, 'console' => $run->view()];
                }
            }
        }

        return ['prepared' => false, 'why' => $why, 'console' => null];
    }
}
