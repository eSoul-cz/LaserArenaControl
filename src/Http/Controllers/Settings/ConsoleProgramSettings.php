<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Agent\AgentStatusReader;
use App\Agent\Commands\AgentCommandService;
use App\Agent\Commands\AgentCommandType;
use App\Agent\Commands\AgentReply;
use App\Agent\Commands\AgentUnavailableException;
use App\Agent\Update\ProgramUpdates;
use App\Devices\ConsolePairing;
use App\Devices\DeviceRegistry;
use App\Devices\DeviceRegistryException;
use App\Devices\PairingException;
use App\Exceptions\ConnectionTimeoutException;
use App\Models\System;
use App\Models\SystemType;
use Lsr\Core\Controllers\Controller;
use Lsr\Core\Requests\Dto\ErrorResponse;
use Lsr\Core\Requests\Dto\SuccessResponse;
use Lsr\Core\Requests\Enums\ErrorType;
use Lsr\Core\Requests\Request;
use Psr\Http\Message\ResponseInterface;

/**
 * LMXControl, the program on a system's console PC (`lac-agent`), in the settings: which control drives the console,
 * stopping and starting the console program, the version it runs, the pairing file for a console PC and disconnecting
 * it. A stop, start or preparation was confirmed by the person who pressed its button.
 */
class ConsoleProgramSettings extends Controller
{
    public function __construct(
        private readonly DeviceRegistry    $registry,
        private readonly AgentStatusReader $status,
        private readonly ConsolePairing    $pairing,
        private readonly ProgramUpdates    $updates,
        private readonly AgentCommandService $commands,
    ) {
    }

    /**
     * `control` 1: LMXControl drives the console; 0: the control used before it. From the next request on. The program
     * on the console PC replaces the old LMXControl before the switch moves to it, and puts it back when it moves away.
     */
    public function control(System $system, Request $request): ResponseInterface {
        $control = $request->getPost('control');
        if ($control !== '0' && $control !== '1') {
            return $this->refuse(lang('Chyba při validaci dat'), 400);
        }
        $systemId = (int) $system->id;
        if ($control === '1' && ! $system->type->controllableByProgram()) {
            return $this->refuse(
                lang('Konzoli tohoto typu LMXControl ovládat neumí, ovládá se dosavadním způsobem. LMXControl na ní může dál naslouchat.', context: 'errors'),
                409,
            );
        }
        $status = $this->status->forSystem($systemId);
        if ($control === '1') {
            // Switching to a program that is not there only breaks loading.
            if ( ! $status->isOnline()) {
                return $this->refuse(lang('Na LMXControl lze přepnout, až bude připojený.', context: 'errors'), 409);
            }
            // The switch is moved first, so that what the program says while it takes over is not answered with
            // releaseControl. Refused or unanswered, it goes back: a program that took over all the same is then asked
            // to give the console back.
            $was = $status->switchedToProgram();
            $this->registry->setConsoleControl($systemId, true);
            if ($status->connection?->controlsConsoleProgram() === true) {
                $reply = $this->command($systemId, AgentCommandType::TAKE_CONTROL);
                if ($reply instanceof ResponseInterface) {
                    $this->registry->setConsoleControl($systemId, $was);
                    return $reply;
                }
            }
            return $this->respond(new SuccessResponse());
        }
        // The way back is always open: the switch moves whether the program answers or not. Until it has given the console
        // back, LAC keeps driving through it and asks it again; the card says so.
        $this->registry->setConsoleControl($systemId, false);
        if ($status->isOnline() && $status->connection?->controlsConsoleProgram() === true) {
            $reply = $this->command($systemId, AgentCommandType::RELEASE_CONTROL);
            if ($reply instanceof ResponseInterface) {
                return $reply;
            }
        }
        return $this->respond(new SuccessResponse());
    }

    /**
     * `action` stop, start or restart of the console program, or modes (preparing the automatic setting of modes). The
     * program does it only when no game is loaded or running and the results are downloaded, and reports its end in
     * its state.
     */
    public function console(System $system, Request $request): ResponseInterface {
        $command = match ($request->getPost('action')) {
            'stop'    => AgentCommandType::CONSOLE_STOP,
            'start'   => AgentCommandType::CONSOLE_START,
            'restart' => AgentCommandType::CONSOLE_RESTART,
            'modes'   => AgentCommandType::PREPARE_MODES,
            default   => null,
        };
        if ($command === null) {
            return $this->refuse(lang('Chyba při validaci dat'), 400);
        }
        $status = $this->status->forSystem((int) $system->id);
        if ( ! $status->isOnline() || $status->connection?->controlsConsoleProgram() !== true) {
            return $this->refuse(lang('LMXControl není připojený.', context: 'errors'), 409);
        }
        if ( ! $status->switchedToProgram() || ! $status->drivesConsole()) {
            return $this->refuse(lang('LMXControl teď konzoli neovládá, proto ji odsud ukončit ani spustit nejde.', context: 'errors'), 409);
        }
        if ($command === AgentCommandType::PREPARE_MODES && $system->type !== SystemType::EVO6) {
            return $this->refuse(lang('Automatické nastavování módů zatím funguje jen na EVO-6.', context: 'errors'), 409);
        }
        $reply = $this->command((int) $system->id, $command);
        return $reply instanceof ResponseInterface ? $reply : $this->respond(new SuccessResponse());
    }

    /**
     * The card's part about who drives and the console program, which the page asks for while a task runs.
     */
    public function state(System $system): ResponseInterface {
        $this->params['system'] = $system;
        $this->params['agentStatus'] = $this->status->forSystem((int) $system->id);
        return $this->view('components/settings/consoleProgramControl');
    }

    /**
     * The download that connects a console PC. It is the only time the new token leaves LAC.
     */
    public function pairing(System $system, Request $request): ResponseInterface {
        $url = $request->getPost('lac', '');
        $refusal = $this->giveBack((int) $system->id);
        if ($refusal !== null) {
            return $refusal;
        }
        try {
            $download = $this->pairing->pair(
                (int) $system->id,
                $system->name,
                is_string($url) ? $url : '',
                $system->type->controllableByProgram(),
                $system->type->sendsLiveHits(),
                // The window on the console PC speaks the language of whoever connects it.
                in_array($this->app->translations->getLangId(), ['cs', 'sk'], true) ? 'cs' : 'en',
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
            $refusal = $this->giveBack((int) $system->id);
            if ($refusal !== null) {
                return $refusal;
            }
            $this->registry->revoke($agent->id);
        }
        return $this->respond(new SuccessResponse());
    }

    /**
     * Before the program is disconnected: one that drives gives the console back, as afterwards it cannot be told to.
     * One that is away cannot be asked; the confirmation says how to get the old LMXControl back on the console PC.
     *
     * @return ResponseInterface|null Null when the program may be disconnected
     */
    private function giveBack(int $systemId): ?ResponseInterface {
        $status = $this->status->forSystem($systemId);
        if (
            ! $status->isOnline()
            || $status->connection?->controlsConsoleProgram() !== true
            || ! ($status->switchedToProgram() || ($status->program()['control'] ?? null) === 'driving')
        ) {
            return null;
        }
        $was = $status->switchedToProgram();
        $this->registry->setConsoleControl($systemId, false);
        $reply = $this->command($systemId, AgentCommandType::RELEASE_CONTROL);
        if ($reply instanceof ResponseInterface) {
            $this->registry->setConsoleControl($systemId, $was);
            return $this->refuse(
                lang('LMXControl konzoli nevrátil starému ovládání, proto zůstává připojený. Zkuste to znovu, až nebude nic dělat. Když to nejde, ukončete LMXControl na počítači konzole, spusťte tam LMXControl.exe restore-old a odpojte ho potom.', context: 'errors'),
                409,
            );
        }
        return null;
    }

    /**
     * What the program answered when it did it, or the response that says why not.
     */
    private function command(int $systemId, AgentCommandType $type): AgentReply | ResponseInterface {
        try {
            $reply = $this->commands->send($systemId, $type);
        } catch (AgentUnavailableException | ConnectionTimeoutException $e) {
            return $this->refuse(lang('LMXControl neodpověděl. Zkontrolujte, že je počítač konzole zapnutý a LMXControl běží.', context: 'errors'), 503, $e->getMessage());
        }
        if ($reply->ok) {
            return $reply;
        }
        $message = match ($reply->code) {
            'busy'        => lang('Teď to nejde: na konzoli je nahraná nebo běžící hra, stahují se výsledky, nebo LMXControl s konzolí právě něco dělá.', context: 'errors'),
            'unsupported' => lang('Tuhle konzoli nebo nastavení to neumí.', context: 'errors'),
            'timeout'     => lang('Konzole to nepotvrdila, podívejte se na její obrazovku.', context: 'errors'),
            default       => lang('LMXControl to neprovedl.', context: 'errors'),
        };
        return $this->refuse($message, 409, $reply->message);
    }

    private function refuse(string $message, int $status, ?string $detail = null): ResponseInterface {
        return $this->respond(new ErrorResponse($message, ErrorType::VALIDATION, $detail), $status);
    }
}
