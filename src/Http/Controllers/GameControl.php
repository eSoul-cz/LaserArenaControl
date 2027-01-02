<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Agent\Commands\AgentCommandType;
use App\Exceptions\ConnectionException;
use App\Groups\Application\GameLinks;
use App\Models\System;
use App\Tools\Console\AgentConsoleGateway;
use App\Tools\Console\ConsoleGateway;
use App\Tools\Console\ConsoleGatewayFactory;
use App\Tools\Console\Setup\ConsolePreparer;
use App\Tools\Console\Setup\ConsoleSetups;
use App\Tools\Console\Setup\SetupMessages;
use App\Tools\Console\Setup\SetupRun;
use Closure;
use Exception;
use InvalidArgumentException;
use Lsr\Core\Controllers\Controller;
use Lsr\Core\Requests\Dto\ErrorResponse;
use Lsr\Core\Requests\Dto\SuccessResponse;
use Lsr\Core\Requests\Enums\ErrorType;
use Lsr\Core\Requests\Request;
use Psr\Http\Message\ResponseInterface;
use Spiral\RoadRunner\Metrics\Metrics;

class GameControl extends Controller
{
    public function __construct(
        private readonly Metrics               $metrics,
        private readonly ConsoleGatewayFactory $gateways,
        private readonly GameLinks             $groupLinks,
        private readonly ConsoleSetups         $setups,
        private readonly ConsolePreparer       $preparer,
    ) {
    }

    /**
     * The write into the console of the system that the page follows (`console-setup` events tell the same), or none.
     */
    public function setup(?System $system = null): ResponseInterface {
        $system ??= System::getDefault();
        if ($system === null) {
            return $this->respond(new ErrorResponse('LaserMaxx IP is not defined'), 500);
        }

        return $this->respond(new SuccessResponse(values: ['console' => $this->setups->last($system)?->view()]));
    }

    /**
     * Writes the style of the next game while the console stands by; the body is the one of its load.
     */
    public function prepare(Request $request, ?System $system = null): ResponseInterface {
        $system ??= System::getDefault();
        if ($system === null) {
            return $this->respond(new ErrorResponse('LaserMaxx IP is not defined'), 500);
        }
        /** @var array<string, mixed> $body */
        $body = (array) $request->getParsedBody();
        try {
            $result = $this->preparer->prepare($system, $body);
        } catch (InvalidArgumentException $e) {
            return $this->respond(new ErrorResponse($e->getMessage(), type: ErrorType::VALIDATION), 400);
        }

        return $this->respond(new SuccessResponse(values: $result));
    }

    /**
     * A load that is not done in this request: 202 while the console is being written, 409 when it cannot be.
     */
    private function followed(SetupRun $run): ResponseInterface {
        if ($run->state !== SetupRun::FAILED) {
            return $this->respond(new SuccessResponse(values: ['console' => $run->view()]), 202);
        }
        $values = ['console' => $run->view()];
        if ($run->fallback !== null) {
            $values['fallback'] = $run->fallback;
        }

        return $this->respond(
            new ErrorResponse((string) $run->message, type: ErrorType::INTERNAL, detail: $run->detail, values: $values),
            409,
        );
    }

    /**
     * A load of today's way: this request sends it and waits for the program.
     *
     * @param Closure(): string $send
     *
     * @throws ConnectionException
     */
    private function now(System $system, ?SetupRun $held, Closure $send): string {
        try {
            return $send();
        } finally {
            $this->setups->answered($system, $held);
        }
    }

    public function status(?System $system = null): ResponseInterface {
        $gateway = $this->getGateway($system);
        if ($gateway === null) {
            return $this->respond(new ErrorResponse('LaserMaxx IP is not defined'), 500);
        }
        $this->metrics->add('control_status', 1);
        $start = microtime(true);
        try {
            $response = $gateway->status();
        } catch (Exception $e) {
            $this->metrics->set('control_time', (microtime(true) - $start) * 1000, ['status']);
            return $this->respond(
                [
                    'status'    => 'error',
                    'error'     => 'Error while getting the game status',
                    'exception' => $e->getMessage(),
                ],
                500,
            );
        }
        $this->metrics->set('control_time', (microtime(true) - $start) * 1000, ['status']);
        return $this->respond(new SuccessResponse(values: ['status' => $response]));
    }

    /**
     * How to reach the console of the system (the default one without a system), or null when there is no way.
     */
    private function getGateway(?System $system = null): ?ConsoleGateway {
        $system ??= System::getDefault();
        if ($system === null) {
            return null;
        }
        return $this->gateways->forSystem($system);
    }

    public function loadSafe(Request $request, ?System $system = null): ResponseInterface {
        $system ??= System::getDefault();
        $gateway = $this->getGateway($system);
        if ($system === null || $gateway === null) {
            return $this->respond(new ErrorResponse('LaserMaxx IP is not defined'), 500);
        }
        $this->metrics->add('control_load', 1);
        $start = microtime(true);
        /** @var string $modeName */
        $modeName = $request->getPost('mode', '');
        if (empty($modeName)) {
            return $this->respond(new ErrorResponse('Missing required parameter - mode'), 400);
        }
        try {
            $response = $gateway->status();
        } catch (ConnectionException $e) {
            return $this->connectionError($gateway, $e);
        }
        if (in_array($response, ['PLAYING', 'DOWNLOAD', 'DOWNLOADING'], true)) {
            return $this->respond(new SuccessResponse(values: ['status' => $response]));
        }
        $run = $this->setups->load($system, $gateway, AgentCommandType::LOAD, $modeName);
        if ($run !== null && ! $run->held) {
            return $this->followed($run);
        }
        try {
            $response = $this->now($system, $run, static fn (): string => $gateway->load($modeName));
        } catch (ConnectionException $e) {
            return $this->connectionError($gateway, $e);
        }
        $this->metrics->set('control_time', (microtime(true) - $start) * 1000, ['loadSafe']);
        if ($response !== 'ok') {
            return $this->commandFailed($gateway, $response);
        }
        return $this->respond(new SuccessResponse());
    }

    /**
     * The console could not be reached: the message names the program that drives this system now, for the person to
     * check.
     */
    private function connectionError(ConsoleGateway $gateway, Exception $e): ResponseInterface {
        $message = $gateway instanceof AgentConsoleGateway
            ? lang(
                'LMXControl není připojený. Zkontrolujte, že je počítač konzole zapnutý a LMXControl běží (ikona vesty u hodin), nebo v Nastavení LG systémů přepněte na dosavadní ovládání.',
                context: 'errors',
            )
            : lang(
                'LMXControl není připojený. Zkontrolujte, že na počítači konzole běží a je dostupný.',
                context: 'errors',
            );
        return $this->respond(
            new ErrorResponse(
                $message,
                type: ErrorType::INTERNAL,
                detail: $e->getMessage(),
                exception: $e,
            ),
            503,
        );
    }

    /**
     * The console's program was reached and did not do what was asked.
     */
    private function commandFailed(ConsoleGateway $gateway, string $response): ResponseInterface {
        $message = $gateway instanceof AgentConsoleGateway
            ? lang('LMXControl příkaz neprovedl.', context: 'errors')
            : 'API call failed';
        return $this->respond(new ErrorResponse($message, detail: $response), 500);
    }

    public function load(Request $request, ?System $system = null): ResponseInterface {
        $system ??= System::getDefault();
        $gateway = $this->getGateway($system);
        if ($system === null || $gateway === null) {
            return $this->respond(new ErrorResponse('LaserMaxx IP is not defined'), 500);
        }
        $start = microtime(true);
        $this->metrics->add('control_load', 1);
        /** @var string $modeName */
        $modeName = $request->getPost('mode', '');
        if (empty($modeName)) {
            return $this->respond(new ErrorResponse('Missing required parameter - mode'), 400);
        }
        $run = $this->setups->load($system, $gateway, AgentCommandType::LOAD, $modeName);
        if ($run !== null && ! $run->held) {
            return $this->followed($run);
        }
        try {
            $response = $this->now($system, $run, static fn (): string => $gateway->load($modeName));
        } catch (ConnectionException $e) {
            return $this->connectionError($gateway, $e);
        }
        $this->metrics->set('control_time', (microtime(true) - $start) * 1000, ['load']);
        if ($response !== 'ok') {
            return $this->commandFailed($gateway, $response);
        }
        return $this->respond(new SuccessResponse());
    }

    public function startSafe(Request $request, ?System $system = null): ResponseInterface {
        $system ??= System::getDefault();
        $gateway = $this->getGateway($system);
        if ($system === null || $gateway === null) {
            return $this->respond(new ErrorResponse('LaserMaxx IP is not defined'), 500);
        }
        $start = microtime(true);
        $this->metrics->add('control_start', 1);
        try {
            $response = $gateway->status();
        } catch (ConnectionException $e) {
            return $this->connectionError($gateway, $e);
        }
        if (in_array($response, ['PLAYING', 'DOWNLOAD', 'DOWNLOADING'], true)) {
            return $this->respond(new SuccessResponse(values: ['status' => $response]));
        }
        if ($response === 'STANDBY') {
            /** @var string $modeName */
            $modeName = $request->getPost('mode', '');
            if (empty($modeName)) {
                return $this->respond(
                    [
                        'status' => 'error',
                        'error'  => 'Missing required parameter - mode',
                        'post'   => $request->getParsedBody(),
                    ],
                    400,
                );
            }
            $run = $this->setups->load($system, $gateway, AgentCommandType::LOAD_START, $modeName);
            if ($run !== null && ! $run->held) {
                return $this->followed($run);
            }
            try {
                $response = $this->now($system, $run, static fn (): string => $gateway->loadStart($modeName));
            } catch (ConnectionException $e) {
                return $this->connectionError($gateway, $e);
            }
            $this->metrics->set('control_time', (microtime(true) - $start) * 1000, ['loadStart']);
        } else {
            try {
                $response = $gateway->start();
            } catch (ConnectionException $e) {
                return $this->connectionError($gateway, $e);
            }
            $this->metrics->set('control_time', (microtime(true) - $start) * 1000, ['start']);
        }
        if ($response !== 'ok') {
            return $this->commandFailed($gateway, $response);
        }
        return $this->respond(new SuccessResponse());
    }

    public function start(?System $system = null): ResponseInterface {
        $gateway = $this->getGateway($system);
        if ($gateway === null) {
            return $this->respond(new ErrorResponse('LaserMaxx IP is not defined'), 500);
        }
        $start = microtime(true);
        $this->metrics->add('control_start', 1);
        try {
            $response = $gateway->start();
        } catch (ConnectionException $e) {
            return $this->connectionError($gateway, $e);
        }
        $this->metrics->set('control_time', (microtime(true) - $start) * 1000, ['start']);
        if ($response !== 'ok') {
            return $this->commandFailed($gateway, $response);
        }
        return $this->respond(new SuccessResponse());
    }

    public function stop(?System $system = null): ResponseInterface {
        $system ??= System::getDefault();
        $gateway = $this->getGateway($system);
        if ($gateway === null) {
            return $this->respond(new ErrorResponse('LaserMaxx IP is not defined'), 500);
        }
        $start = microtime(true);
        $this->metrics->add('control_stop', 1);
        // First: a load waiting for a write must not reach a console the staff stop, whatever becomes of the stop
        $onlyWaiting = $system !== null && $this->setups->stop($system);
        $failed = null;
        try {
            $response = $gateway->end();
            $this->metrics->set('control_time', (microtime(true) - $start) * 1000, ['end']);
            if ($response !== 'ok') {
                $failed = $this->commandFailed($gateway, $response);
            }
        } catch (ConnectionException $e) {
            $failed = $this->connectionError($gateway, $e);
        }
        // The console refuses, or answers too late, an `end` with nothing to end: the stop did its job all the same
        if ($failed !== null && ! ($onlyWaiting && $this->nothingLoaded($gateway))) {
            return $failed;
        }
        // Only now, with the command at the console: nothing of the groups keeps a stop from it
        $systemId = $system?->id;
        if ($systemId !== null) {
            $this->groupLinks->cancelled($systemId);
        }
        return $this->respond($failed === null ? new SuccessResponse() : new SuccessResponse(SetupMessages::waitingDropped()));
    }

    /** Whether the console still says that no game is loaded or running */
    private function nothingLoaded(ConsoleGateway $gateway): bool {
        try {
            // `UNKNOWN`: the console is closed, as while a `sync` writes it
            return in_array($gateway->status(), ['STANDBY', 'UNKNOWN'], true);
        } catch (ConnectionException) {
            return false;
        }
    }

    public function retryDownload(?System $system = null): ResponseInterface {
        $gateway = $this->getGateway($system);
        if ($gateway === null) {
            return $this->respond(new ErrorResponse('LaserMaxx IP is not defined'), 500);
        }
        $start = microtime(true);
        try {
            $response = $gateway->retryDownload();
        } catch (ConnectionException $e) {
            return $this->connectionError($gateway, $e);
        }
        $this->metrics->set('control_time', (microtime(true) - $start) * 1000, ['retryDownload']);
        if ($response !== 'ok') {
            return $this->commandFailed($gateway, $response);
        }
        return $this->respond(new SuccessResponse());
    }

    public function cancelDownload(?System $system = null): ResponseInterface {
        $gateway = $this->getGateway($system);
        if ($gateway === null) {
            return $this->respond(new ErrorResponse('LaserMaxx IP is not defined'), 500);
        }
        $start = microtime(true);
        try {
            $response = $gateway->cancelDownload();
        } catch (ConnectionException $e) {
            return $this->connectionError($gateway, $e);
        }
        $this->metrics->set('control_time', (microtime(true) - $start) * 1000, ['cancelDownload']);
        if ($response !== 'ok') {
            return $this->commandFailed($gateway, $response);
        }
        return $this->respond(new SuccessResponse());
    }
}
