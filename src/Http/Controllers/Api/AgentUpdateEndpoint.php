<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Agent\Update\AgentReleases;
use App\Core\App;
use App\Devices\Device;
use App\Devices\DeviceRegistry;
use App\Devices\DeviceType;
use Lsr\Core\Controllers\ApiController;
use Lsr\Core\Requests\Dto\ErrorResponse;
use Lsr\Core\Requests\Enums\ErrorType;
use Lsr\Core\Requests\Request;
use Nyholm\Psr7\Response;
use Psr\Http\Message\ResponseInterface;

/**
 * The self-update of the LaserMaxx PC program (`docs/protocol.md` of lac-agent, "Self-update"). A program is offered the
 * version a person chose for its system in the settings, and nothing while none is chosen. Authenticated by the
 * program's own token, like the other agent endpoints.
 *
 * - `GET /api/agent/v0/update?os=windows&arch=386&version=…`: 204, or the manifest of the chosen version.
 * - `GET /api/agent/v0/update/{version}/windows-{arch}`: the file of the manifest.
 */
class AgentUpdateEndpoint extends ApiController
{
    public function __construct(
        private readonly DeviceRegistry $registry,
        private readonly AgentReleases  $releases,
    ) {
    }

    public function manifest(Request $request): ResponseInterface {
        $device = $this->agent($request);
        if ($device === null) {
            return $this->unauthorized();
        }
        $version = $device->updateVersion;
        $architecture = $request->getGet('arch');
        if (
            $version === null
            || $request->getGet('os') !== 'windows'
            || ! in_array($architecture, AgentReleases::ARCHITECTURES, true)
        ) {
            return new Response(204);
        }

        $file = $this->releases->file($version, $architecture);
        if ($file === null) {
            // Not "nothing to do": a person chose this version, so the program's log should say why it does not come
            App::getInstance()->getLogger()->error(
                sprintf('Release %s (%s) of the console program is missing or does not match SHA256SUMS', $version, $architecture),
            );
            return $this->respond(
                new ErrorResponse('The chosen version is missing or damaged on LAC.', ErrorType::VALIDATION),
                409,
            );
        }

        return $this->respond([
            'version' => $file->version,
            // Relative to the manifest's address, so that it holds under any path LAC is served at
            'url'     => 'update/' . rawurlencode($file->version) . '/windows-' . $file->architecture,
            'sha256'  => $file->sha256,
            'size'    => $file->size,
        ]);
    }

    public function download(Request $request, string $version, string $platform): ResponseInterface {
        $device = $this->agent($request);
        if ($device === null) {
            return $this->unauthorized();
        }
        // Only what the manifest of this program names
        $file = $version === $device->updateVersion && str_starts_with($platform, 'windows-')
            ? $this->releases->file($version, substr($platform, strlen('windows-')))
            : null;
        $content = $file === null ? false : fopen($file->path, 'rb');
        if ($file === null || $content === false) {
            return $this->respond(new ErrorResponse('No such release for this program.', ErrorType::NOT_FOUND), 404);
        }
        return new Response(
            200,
            [
                'Content-Type'   => 'application/octet-stream',
                'Content-Length' => (string) $file->size,
                'Cache-Control'  => 'no-store',
            ],
            $content,
        );
    }

    private function agent(Request $request): ?Device {
        $device = $this->registry->authenticate($request->getHeaderLine(AgentEndpoint::TOKEN_HEADER));
        return $device?->type === DeviceType::AGENT ? $device : null;
    }

    private function unauthorized(): ResponseInterface {
        return $this->respond(
            new ErrorResponse('The device token is missing or not accepted.', ErrorType::ACCESS),
            401,
        );
    }
}
