<?php

declare(strict_types=1);

namespace App\Groups\Application;

use App\Core\Telemetry\Telemetry;
use App\Groups\Infrastructure\GroupSyncRepository;
use App\Services\LaserLiga\LigaApi;
use GuzzleHttp\Exception\GuzzleException;
use Lsr\LgDomain\Contract\V2\GroupItem;
use Lsr\LgDomain\Contract\V2\GroupResult;
use Lsr\LgDomain\Contract\V2\GroupsMessage;
use Lsr\LgDomain\Contract\V2\GroupsResponse;
use Lsr\LgDomain\Contract\V2\SyncStatus;
use Lsr\LgDomain\Exception\InvalidContract;
use Psr\Clock\ClockInterface;
use Symfony\Component\Lock\LockFactory;
use Throwable;

/**
 * Sends the session groups to LaserLiga, one group a message.
 *
 * It sends the state, not the events: a group behind its revision is built anew when it is sent, and replaces what
 * LaserLiga has of it. So a message may go out again or late, and nothing is lost while the arena is offline. A message
 * equal to the one LaserLiga took is not sent. One sender at a time, so that no older state follows a newer one.
 */
final class GroupSync
{
    private const string PATH = 'session-groups';

    /** A slow or missing internet must not hold the other jobs */
    private const array TIMEOUTS = ['connect_timeout' => 3, 'timeout' => 10];

    /** Groups sent in one run; the rest goes in the next */
    private const int PER_RUN = 10;

    /** A LaserLiga that does not know the address yet (not updated) is asked again after this, seconds */
    private const int UNKNOWN_SECONDS = 3600;

    /** A LaserLiga that cannot be reached or takes nothing */
    private const int OFF_SECONDS = 300;

    /** One group LaserLiga refused */
    private const int REFUSED_SECONDS = 3600;

    /** Nothing is sent before this (unix time) */
    private int $notBefore = 0;

    public function __construct(
        private readonly PhoneSetup          $liga,
        private readonly GroupSyncRepository $states,
        private readonly GroupSyncMessage    $messages,
        private readonly LigaApi             $api,
        private readonly LockFactory         $locks,
        private readonly ClockInterface      $clock,
    ) {
    }

    public function sync(): void {
        // The groups are on and the address and the key of LaserLiga are set, as joining by phone needs them
        if ( ! $this->liga->available() || $this->now() < $this->notBefore) {
            return;
        }
        $lock = $this->locks->createLock('group-sync', 300);
        if ( ! $lock->acquire()) {
            return;
        }
        try {
            $this->send();
        } finally {
            $lock->release();
        }
    }

    private function send(): void {
        foreach ($this->states->removed($this->now(), self::PER_RUN) as $groupId) {
            if ( ! $this->remove($groupId)) {
                return;
            }
        }
        foreach ($this->states->changed($this->now(), self::PER_RUN) as [$groupId, $revision, $sentHash]) {
            try {
                if ( ! $this->group($groupId, $revision, $sentHash)) {
                    return;
                }
            } catch (GroupError) {
                // Deleted meanwhile: LaserLiga is told in the next run
            } catch (Throwable $e) {
                Telemetry::logger(LOG_DIR, 'groups')->exception($e);
                $this->states->postpone($groupId, $this->now() + self::REFUSED_SECONDS);
            }
        }
    }

    /**
     * @return bool False when LaserLiga takes nothing now
     * @throws Throwable
     */
    private function group(int $groupId, int $revision, ?string $sentHash): bool {
        $document = $this->messages->of($groupId);
        // A group just made has nothing to show
        if ($sentHash === null && $document->games === [] && $document->group->members() === []) {
            $this->states->seen($groupId, $revision);
            return true;
        }
        $json = new GroupsMessage([$document])->toJson();
        $hash = hash('sha256', $json);
        if ($hash === $sentHash) {
            $this->states->seen($groupId, $revision);
            return true;
        }
        $this->states->sending($groupId);
        $result = $this->post($json, $groupId);
        if ($result === null) {
            return false;
        }
        if ($result->status === SyncStatus::Rejected) {
            $this->refused($groupId);
            return true;
        }
        $url = $result->url;
        $this->states->sent(
            $groupId,
            $revision,
            $hash,
            // It goes into a QR code and onto paper: a web address that fits, or none
            $url !== null && preg_match('~^https?://\S+$~', $url) === 1 && strlen($url) <= 255 ? $url : null,
        );

        return true;
    }

    /** @return bool False when LaserLiga takes nothing now */
    private function remove(int $groupId): bool {
        $result = $this->post(new GroupsMessage(removedSessionGroups: [$groupId])->toJson(), $groupId);
        if ($result === null) {
            return false;
        }
        if ($result->status === SyncStatus::Rejected) {
            $this->refused($groupId);
        } else {
            $this->states->forget($groupId);
        }

        return true;
    }

    /**
     * @return GroupResult|null LaserLiga's answer for the group; null when it takes nothing now, so nothing else is tried
     */
    private function post(string $json, int $groupId): ?GroupResult {
        try {
            // Often repeated: not listed in the log of calls
            $response = $this->api->unloggedClient()->request(
                'POST',
                self::PATH,
                self::TIMEOUTS + ['headers' => ['Content-Type' => 'application/json'], 'body' => $json, 'http_errors' => false],
            );
        } catch (GuzzleException $e) {
            // Only what failed: this repeats as long as LaserLiga is out of reach
            return $this->wait(self::OFF_SECONDS, 'LaserLiga cannot be reached (' . $e::class . ').');
        }
        $status = $response->getStatusCode();
        if ($status === 404) {
            return $this->wait(self::UNKNOWN_SECONDS, 'This LaserLiga does not take session groups yet (404).');
        }
        if ($status >= 200 && $status < 300) {
            try {
                $result = GroupsResponse::fromJson((string) $response->getBody())->result(GroupItem::SessionGroup, $groupId);
            } catch (InvalidContract) {
                return $this->wait(self::OFF_SECONDS, 'The answer is not from LaserLiga (' . $status . ').');
            }
            if ($result !== null) {
                return $result;
            }
        } elseif ($status < 400 || in_array($status, [401, 403, 408, 429, 502, 503, 504], true)) {
            return $this->wait(self::OFF_SECONDS, 'LaserLiga answered ' . $status . '.');
        }

        // This message was not taken; another group may well be
        return new GroupResult(GroupItem::SessionGroup, $groupId, SyncStatus::Rejected);
    }

    private function wait(int $seconds, string $why): null {
        $this->notBefore = $this->now() + $seconds;
        Telemetry::logger(LOG_DIR, 'groups')->warning(
            'Sending groups: ' . $why . ' The next try is in ' . $seconds . ' seconds.',
        );

        return null;
    }

    private function refused(int $groupId): void {
        $this->states->postpone($groupId, $this->now() + self::REFUSED_SECONDS);
        Telemetry::logger(LOG_DIR, 'groups')->error('Sending groups: LaserLiga did not take the group ' . $groupId . '.');
    }

    private function now(): int {
        return $this->clock->now()->getTimestamp();
    }
}
