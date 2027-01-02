<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Agent\AgentStatusReader;
use App\Agent\Update\ProgramUpdates;
use App\Devices\ConsolePairing;
use App\Devices\DeviceRegistry;
use App\Devices\DeviceRegistryException;
use App\Devices\PairingException;
use App\Models\System;
use Lsr\Core\Controllers\Controller;
use Lsr\Core\Requests\Dto\ErrorResponse;
use Lsr\Core\Requests\Dto\SuccessResponse;
use Lsr\Core\Requests\Enums\ErrorType;
use Lsr\Core\Requests\Request;
use Psr\Http\Message\ResponseInterface;

/**
 * The program on a system's console PC (`lac-agent`) in the settings: which control drives the console, the version
 * it runs, the pairing file for a console PC and disconnecting it.
 */
class ConsoleProgramSettings extends Controller
{
    public function __construct(
        private readonly DeviceRegistry    $registry,
        private readonly AgentStatusReader $status,
        private readonly ConsolePairing    $pairing,
        private readonly ProgramUpdates    $updates,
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
                $system->type->sendsLiveHits(),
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
     * Another try at LAC's version after a failed update. The console PC gets it at its next quiet moment.
     */
    public function retry(System $system): ResponseInterface {
        $agent = $this->registry->agentForSystem((int) $system->id);
        if ($agent === null) {
            return $this->refuse(lang('Nejdřív program připojte.', context: 'errors'), 409);
        }
        $this->updates->retry($agent);
        return $this->respond(new SuccessResponse());
    }

    /**
     * The card's part about the program's version, which the page asks for while it may change by itself.
     */
    public function version(System $system): ResponseInterface {
        $status = $this->status->forSystem((int) $system->id);
        $this->params['agentStatus'] = $status;
        $this->params['update'] = $this->updates->view($status);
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
