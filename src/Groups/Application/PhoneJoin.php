<?php

declare(strict_types=1);

namespace App\Groups\Application;

use App\Core\Telemetry\Telemetry;
use App\GameModels\Vest;
use App\Groups\Infrastructure\GroupRepository;
use App\Groups\Infrastructure\GroupRow;
use App\Groups\Infrastructure\JoinRepository;
use App\Models\System;
use App\Services\LaserLiga\LigaApi;
use DateTimeInterface;
use Dibi\Row;
use GuzzleHttp\Exception\BadResponseException;
use GuzzleHttp\Exception\GuzzleException;
use JsonException;
use Throwable;

/**
 * Joining a group by QR code through LaserLiga (G-35). LAC is reachable only inside the arena, so it opens a link there,
 * and then asks every few seconds for what the phones entered; the same request renews the link and says what LAC has of
 * each entry. The protocol: tests/Fixtures/GroupJoin/messages.json.
 */
final readonly class PhoneJoin
{
    /** A slow or missing internet must not hold the drawer or the other jobs */
    private const array TIMEOUTS = ['connect_timeout' => 3, 'timeout' => 5];

    /** An exchange older than this says nothing about the present */
    private const int FRESH_SECONDS = 120;

    public function __construct(
        private PhoneSetup      $setup,
        private GroupRepository $repository,
        private JoinRepository  $links,
        private PhoneEntries    $entries,
        private GroupChanges    $changes,
        private LigaApi         $api,
        private TabletAccounts  $accounts,
    ) {
    }

    /**
     * The group's code, opened now when there is none. Asking again is how the dialog with it stays up to date.
     *
     * @return array{name:string,url:string|null,working:bool} `url` is null while LaserLiga cannot be reached
     * @throws GroupError
     */
    public function open(int $groupId): array {
        if ( ! $this->setup->available()) {
            throw GroupError::notFound();
        }
        $group = $this->changes->open($groupId);
        if ( ! $group->active) {
            throw GroupError::conflict('archived', lang('Skupina je v archivu.', context: 'groups'));
        }
        $link = $this->links->link($groupId);
        if ($link === null) {
            $this->api->reloadSettings();
            try {
                $answer = $this->send('PUT', 'group-join/' . $groupId, $this->group($group));
                $url = is_string($answer['url'] ?? null) ? $answer['url'] : throw new JsonException('No address');
            } catch (GuzzleException | JsonException $e) {
                $this->log($e);

                return ['name' => $group->name, 'url' => null, 'working' => false];
            }
            $this->links->insertLink($groupId, $url);
            $link = $this->links->link($groupId) ?? throw GroupError::notFound();
        }

        $ok = $link->ok_at;

        return [
            'name'    => $group->name,
            'url'     => (string) $link->url,
            'working' => ! $link->failed && $ok instanceof DateTimeInterface
                && $ok->getTimestamp() > time() - self::FRESH_SECONDS,
        ];
    }

    /** One exchange for every open link; ends the links of the groups that are no longer active */
    public function sync(): void {
        if ( ! $this->setup->available()) {
            return;
        }
        foreach ($this->links->links() as $link) {
            $groupId = (int) $link->group_id;
            try {
                $group = $this->repository->find($groupId);
                if ($group === null || ! $group->active) {
                    $this->send('DELETE', 'group-join/' . $groupId);
                    $this->links->deleteLink($groupId);
                    continue;
                }
                $this->exchange($group, $link);
            } catch (GuzzleException | JsonException $e) {
                // Ended there (not heard of for a day): the next code is a new one. Only this says so: a 404 is an older
                // LaserLiga or a wrong address, and a link forgotten while it is open would double what it brought
                if ($e instanceof BadResponseException && $e->getResponse()->getStatusCode() === 410) {
                    $this->links->deleteLink($groupId);
                    continue;
                }
                $this->log($e);
                $this->links->unreachable();

                return;
            } catch (GroupError $e) {
                // One group's entry that cannot be taken must not hold the others' codes
                Telemetry::logger(LOG_DIR, 'groups')->exception($e);
            }
        }
    }

    /**
     * @throws GuzzleException
     * @throws JsonException
     */
    private function exchange(GroupRow $group, Row $link): void {
        $cursor = (int) $link->cursor;
        $states = $this->entries->report($group->id);
        $answer = $this->send(
            'POST',
            'group-join/' . $group->id . '/sync',
            [...$this->group($group), 'cursor' => $cursor, 'states' => array_values($states)],
        );
        $new = $this->entries->unseen($group->id, $answer['entries'] ?? []);
        // Before the write: LaserLiga may be asked for an account the arena does not know, and the group is not to wait
        foreach ($new as $entry) {
            if ( ! $entry['removed'] && ($entry['code'] ?? null) !== null) {
                $this->keep((string) $entry['code']);
            }
        }
        $next = (int) ($answer['cursor'] ?? $cursor);
        // One transaction: what was taken and the cursor that says so are saved together
        $write = function () use ($group, $new, $states, $next): void {
            $this->entries->apply($group->id, $new);
            // Only now: whether the operator changed something is asked of what LaserLiga was told before
            $this->entries->told($group->id, array_diff_key($states, array_column($new, null, 'id')));
            $this->links->reached($group->id, $next);
        };
        if ($new === []) {
            $this->changes->transaction($write);
        } else {
            $this->changes->change($group->id, $write);
        }
    }

    /** The account's player is stored, so that a game given to the person has their account */
    private function keep(string $code): void {
        try {
            $this->accounts->keep($code);
        } catch (Throwable $e) {
            // The person keeps the code all the same
            Telemetry::logger(LOG_DIR, 'groups')->exception($e);
        }
    }

    /**
     * What phones are shown of the group, and what a typed name is checked against: names and teams, and nothing of money,
     * stars or notes. The account code and the entry that made a person are for the check; no phone is shown them.
     *
     * @return array{name:string,teams:list<array{id:int,name:string}>,people:list<array{name:string,team:int|null,code:string|null,entry:int|null}>,vests:list<int>}
     */
    private function group(GroupRow $group): array {
        $teams = [];
        $teamOf = [];
        $teamPeople = $this->repository->teamPeople($group->id);
        foreach ($this->repository->teams($group->id) as $team) {
            if ($team->retired_at === null) {
                $teams[] = ['id' => (int) $team->id, 'name' => (string) $team->name];
                foreach ($teamPeople[(int) $team->id] ?? [] as $personId) {
                    $teamOf[$personId] = (int) $team->id;
                }
            }
        }
        $entryOf = [];
        foreach ($this->links->entries($group->id) as $entry => $row) {
            if ($row->owned && $row->member_id !== null) {
                $entryOf[(int) $row->member_id] = $entry;
            }
        }
        $people = [];
        foreach ($this->repository->members([$group->id]) as $member) {
            $people[] = [
                'name'  => $member->displayName(),
                'team'  => $teamOf[$member->id] ?? null,
                'code'  => $member->code,
                'entry' => $entryOf[$member->id] ?? null,
            ];
        }
        $system = System::getDefault();

        return [
            'name'   => $group->name,
            'teams'  => $teams,
            'people' => $people,
            'vests'  => $system === null
                ? []
                : array_values(array_map(static fn (Vest $vest): int => (int) $vest->vestNum, Vest::getForSystem($system))),
        ];
    }

    /**
     * @param array<string,mixed>|null $body
     *
     * @return array<array-key,mixed>
     * @throws GuzzleException
     * @throws JsonException
     */
    private function send(string $method, string $path, ?array $body = null): array {
        // Names, account codes and the address of the code go to and fro every few seconds: none of it into a log
        $response = $this->api->unloggedClient()->request(
            $method,
            $path,
            self::TIMEOUTS + ($body === null ? [] : ['json' => $body]),
        );
        $answer = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);

        return is_array($answer) ? $answer : [];
    }

    private function log(GuzzleException | JsonException $e): void {
        // Not the exception itself: its message holds the request
        Telemetry::logger(LOG_DIR, 'groups')->warning(
            'Joining by phone: LaserLiga cannot be reached (' . $e::class . ', ' . $e->getCode() . ').',
        );
    }
}
