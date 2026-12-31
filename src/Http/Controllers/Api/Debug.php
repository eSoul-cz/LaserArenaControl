<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Core\App;
use App\Core\Telemetry\Telemetry;
use App\Core\Workers\WorkerPools;
use Lsr\Core\Controllers\ApiController;
use Lsr\Core\Requests\Request;
use Lsr\Logging\Exceptions\DirectoryCreationException;
use Psr\Http\Message\ResponseInterface;
use Throwable;

class Debug extends ApiController
{
    public function __construct(private readonly WorkerPools $pools) {
    }

    public function disable(): ResponseInterface {
        /** @var string $contents */
        $contents = file_get_contents(PRIVATE_DIR . 'config.ini');
        if (
            file_put_contents(
                PRIVATE_DIR . 'config.ini',
                str_replace('DEBUG = true', 'DEBUG = false', $contents),
            ) === false
        ) {
            return $this->respond(['error' => 'Cannot write to config file.'], 500);
        }
        $this->restartWorkers();
        return $this->respond(['success' => true]);
    }

    public function incrementCache(): ResponseInterface {
        $version = App::getInstance()->getCacheVersion();
        /** @var string $contents */
        $contents = file_get_contents(PRIVATE_DIR . 'config.ini');
        if (
            file_put_contents(
                PRIVATE_DIR . 'config.ini',
                str_replace('CACHE_VERSION = ' . $version, 'CACHE_VERSION = ' . ($version + 1), $contents),
            ) === false
        ) {
            return $this->respond(['error' => 'Cannot write to config file.'], 500);
        }
        return $this->respond(['success' => true]);
    }

    public function enable(): ResponseInterface {
        /** @var string $contents */
        $contents = file_get_contents(PRIVATE_DIR . 'config.ini');
        if (
            file_put_contents(
                PRIVATE_DIR . 'config.ini',
                str_replace('DEBUG = false', 'DEBUG = true', $contents),
            ) === false
        ) {
            return $this->respond(['error' => 'Cannot write to config file.'], 500);
        }
        $this->restartWorkers();
        return $this->respond(['success' => true]);
    }

    /**
     * The debug switch is also a constant, the choice of the DI files and the mode of Tracy, all decided when a process
     * starts: the workers are replaced. A `config.ini` edited by hand needs the same (`GET /roadrunner/reset`).
     */
    private function restartWorkers(): void {
        try {
            $this->pools->restart();
        } catch (Throwable $e) {
            // The switch is written; workers that could not be replaced take it over as they are recycled
            Telemetry::logger(LOG_DIR . 'api/', 'debug')->warning('Cannot restart the workers.', ['exception' => $e]);
        }
    }

    public function pwd(Request $request): ResponseInterface {
        try {
            $logger = Telemetry::logger(LOG_DIR . 'api/', 'mount');
            $logger->info('Executing pwd (' . $request->getIp() . ')');
        } catch (DirectoryCreationException) {
            $logger = null;
        }

        /** @var string|false $out */
        $out = exec('pwd 2>&1', $output, $returnCode);

        if ($out === false || $returnCode !== 0) {
            $logger?->warning('Cannot execute command');
            $logger?->debug(json_encode($out, JSON_THROW_ON_ERROR));
            $logger?->debug(json_encode($output, JSON_THROW_ON_ERROR));
            return $this->respond(['error' => 'Cannot execute pwd', 'errorCode' => $returnCode], 500);
        }
        return $this->respond(['success' => true, 'output' => $out]);
    }

    public function glob(Request $request): ResponseInterface {
        /** @var string $param */
        $param = $request->getGet('param', '');
        $param = urldecode($param);
        if (empty($param)) {
            return $this->respond(['error' => 'Missing required argument "param".'], 400);
        }
        return $this->respond(['success' => true, 'output' => glob($param)]);
    }

    public function whoami(Request $request): ResponseInterface {
        try {
            $logger = Telemetry::logger(LOG_DIR . 'api/', 'mount');
            $logger->info('Executing whoami (' . $request->getIp() . ')');
        } catch (DirectoryCreationException) {
            $logger = null;
        }

        /** @var string|false $out */
        $out = exec('whoami 2>&1', $output, $returnCode);

        if ($out === false || $returnCode !== 0) {
            $logger?->warning('Cannot execute command');
            $logger?->debug(json_encode($out, JSON_THROW_ON_ERROR));
            $logger?->debug(json_encode($output, JSON_THROW_ON_ERROR));
            return $this->respond(['error' => 'Cannot execute whoami', 'errorCode' => $returnCode], 500);
        }
        return $this->respond(['success' => true, 'output' => $out]);
    }
}
