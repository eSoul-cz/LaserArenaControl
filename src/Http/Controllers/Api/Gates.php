<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Core\Info;
use App\Tools\GatesController;
use Exception;
use Lsr\Core\Controllers\ApiController;
use Psr\Http\Message\ResponseInterface;

class Gates extends ApiController
{
    public function start(): ResponseInterface {
        foreach (self::addresses() as $ip) {
            try {
                GatesController::start($ip);
            } catch (Exception $e) {
                return $this->respond(['status' => 'error', 'error' => $e->getMessage()], 500);
            }
        }
        return $this->respond(['status' => 'ok']);
    }

    public function stop(): ResponseInterface {
        foreach (self::addresses() as $ip) {
            try {
                GatesController::end($ip);
            } catch (Exception $e) {
                return $this->respond(['status' => 'error', 'error' => $e->getMessage()], 500);
            }
        }
        return $this->respond(['status' => 'ok']);
    }

    /**
     * Read at every call: the controller is built once in a worker's life, and the addresses can be changed meanwhile.
     *
     * @return string[]
     */
    private static function addresses(): array {
        return (array) Info::get('gates_ips', []);
    }
}
