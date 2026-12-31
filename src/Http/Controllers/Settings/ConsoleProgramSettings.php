<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Agent\AgentStatusReader;
use App\Agent\Commands\AgentCommandService;
use App\Agent\Commands\AgentCommandType;
use App\Agent\Commands\AgentUnavailableException;
use App\Agent\Update\AgentReleases;
use App\Core\Telemetry\Telemetry;
use App\Devices\ConsolePairing;
use App\Devices\DeviceRegistry;
use App\Devices\DeviceRegistryException;
use App\Devices\PairingException;
use App\Exceptions\ConnectionTimeoutException;
use App\Models\System;
use Lsr\Core\Controllers\Controller;
use Lsr\Core\Requests\Dto\ErrorResponse;
use Lsr\Core\Requests\Dto\SuccessResponse;
use Lsr\Core\Requests\Enums\ErrorType;
use Lsr\Core\Requests\Request;
use Psr\Http\Message\ResponseInterface;

/**
 * The program on a system's console PC (`lac-agent`) in the settings: which control drives the console, the version
 * it is to run, the pairing file for a console PC and disconnecting it.
 */
class ConsoleProgramSettings extends Controller
{
    public function __construct(
        private readonly DeviceRegistry    $registry,
        private readonly AgentStatusReader $status,
        private readonly ConsolePairing    $pairing,
        private readonly AgentReleases     $releases,
        private readonly AgentCommandService $commands,
    ) {
    }

    /**
     * `control` 1: the program drives the console; 0: the control used without it. From the next request on.
     */
    public function control(System $system, Request $request): ResponseInterface {
        $control = $request->getPost('control');
        if ($control !== '0' && $control !== '1') {
            return $this->refuse(lang('Chyba při validaci dat'), 400);
        }
        $systemId = (int) $system->id;
        if ($control === '1' && ! $system->type->controllableByProgram()) {
            return $this->refuse(
                lang('Konzoli tohoto typu nový program ovládat neumí, ovládá se dosavadním způsobem. Program na ní může dál naslouchat.', context: 'errors'),
                409,
            );
        }
        // Switching to a program that is not there only breaks loading; the way back is always open.
        if ($control === '1' && ! $this->status->forSystem($systemId)->isOnline()) {
            return $this->refuse(lang('Na nový program lze přepnout, až bude připojený.', context: 'errors'), 409);
        }
        $this->registry->setConsoleControl($systemId, $control === '1');
        return $this->respond(new SuccessResponse());
    }

    /**
     * The download that connects a console PC. It is the only time the new token leaves LAC.
     */
    public function pairing(System $system, Request $request): ResponseInterface {
        $url = $request->getPost('lac', '');
        try {
            $download = $this->pairing->pair(
                (int) $system->id,
                $system->name,
                is_string($url) ? $url : '',
                $system->type->controllableByProgram(),
            );
        } catch (PairingException $e) {
            return $this->refuse($e->getMessage(), 400);
        } catch (DeviceRegistryException $e) {
            // Another registration of the system won the race.
            return $this->refuse(lang('Program se nepodařilo připojit, obnovte stránku a zkuste to znovu.', context: 'errors'), 409, $e->getMessage());
        }
        return $this->respond(
            $download->content,
            200,
            [
                'Content-Type'        => $download->contentType,
                'Content-Disposition' => 'attachment; filename="' . $download->fileName . '"',
                'Cache-Control'       => 'no-store',
            ],
        );
    }

    /**
     * `version`: the release the console PC is to run; empty offers it no update. The program is asked to look at once
     * and otherwise finds the choice by itself within a few hours.
     */
    public function version(System $system, Request $request): ResponseInterface {
        $version = $request->getPost('version');
        if ( ! is_string($version) || ($version !== '' && ! in_array($version, $this->releases->versions(), true))) {
            return $this->refuse(lang('Chyba při validaci dat'), 400);
        }
        $systemId = (int) $system->id;
        // A file LAC would not hand out is refused here, where a person sees it: the program's own request fails silently.
        $architecture = $this->status->forSystem($systemId)->programArchitecture() ?? AgentReleases::DEFAULT_ARCHITECTURE;
        if ($version !== '' && $this->releases->file($version, $architecture) === null) {
            return $this->refuse(
                sprintf(lang('Soubor programu verze %s na LAC chybí nebo nesouhlasí s kontrolním součtem.', context: 'errors'), $version),
                409,
            );
        }
        try {
            $this->registry->setUpdateVersion($systemId, $version === '' ? null : $version);
        } catch (DeviceRegistryException $e) {
            return $this->refuse(lang('Nejdřív program připojte.', context: 'errors'), 409, $e->getMessage());
        }
        $warning = null;
        if ($version !== '' && $this->status->forSystem($systemId)->isOnline()) {
            try {
                $reply = $this->commands->send($systemId, AgentCommandType::UPDATE, timeoutSeconds: 10);
                if ( ! $reply->tookUpdate()) {
                    Telemetry::logger(LOG_DIR, 'agent')->warning(
                        'The program did not take the chosen version.',
                        ['system' => $systemId, 'version' => $version, 'code' => $reply->code, 'message' => $reply->message],
                    );
                    $warning = sprintf(
                        lang('Volba je uložená, ale program verzi teď neinstaluje. Jeho odpověď: %s', context: 'errors'),
                        $reply->message ?? $reply->code ?? '–',
                    );
                }
            } catch (AgentUnavailableException | ConnectionTimeoutException) {
                // The choice is saved; the program asks for it again by itself.
            }
        }
        return $this->respond(new SuccessResponse(values: $warning === null ? null : ['warning' => $warning]));
    }

    /**
     * What runs and what became of the chosen version, as the card shows it: it asks while it waits for the program.
     */
    public function versionState(System $system): ResponseInterface {
        $status = $this->status->forSystem((int) $system->id);
        $this->params['agentStatus'] = $status;
        $this->params['damagedChoice'] = $this->releases->cannotHandOutChoice($status);
        return $this->view('components/settings/consoleProgramVersion');
    }

    public function revoke(System $system): ResponseInterface {
        $agent = $this->registry->agentForSystem((int) $system->id);
        if ($agent !== null) {
            $this->registry->revoke($agent->id);
        }
        return $this->respond(new SuccessResponse());
    }

    private function refuse(string $message, int $status, ?string $detail = null): ResponseInterface {
        return $this->respond(new ErrorResponse($message, ErrorType::VALIDATION, $detail), $status);
    }
}
