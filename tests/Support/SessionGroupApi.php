<?php

declare(strict_types=1);

namespace Tests\Support;

use Lsr\Core\Requests\Exceptions\RouteNotFoundException;

/** The endpoints of the session groups, asked in this process */
trait SessionGroupApi
{
    /**
     * @param array<string,mixed>|null $body
     *
     * @return array{int,array<string,mixed>} Status and the decoded answer
     */
    private function api(string $method, string $path, ?array $body = null): array {
        try {
            $response = InProcessClient::send($method, $path, $body === null ? null : json_encode($body, JSON_THROW_ON_ERROR));
        } catch (RouteNotFoundException) {
            return [404, []];
        }
        $response->getBody()->rewind();

        return [$response->getStatusCode(), (array) json_decode($response->getBody()->getContents(), true)];
    }

    /**
     * @param array<string,mixed>|null $body
     *
     * @return array<string,mixed> The answer of a request that succeeds
     */
    private function ok(string $method, string $path, ?array $body = null): array {
        [$status, $answer] = $this->api($method, $path, $body);
        self::assertSame(200, $status, (string) json_encode($answer, JSON_UNESCAPED_UNICODE));

        return $answer;
    }

    /**
     * @return array<string,int> Person by display name
     */
    private function people(int $groupId): array {
        return array_column($this->ok('GET', '/groups/' . $groupId)['persons'], 'id', 'displayName');
    }
}
