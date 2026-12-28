<?php

declare(strict_types=1);

namespace App\Groups\Application;

use App\Groups\Application\View\Tablet;
use App\Groups\Infrastructure\TabletRepository;
use App\Groups\Infrastructure\TabletRow;
use App\Services\EventService;
use DateTimeImmutable;
use DateTimeInterface;

/**
 * The customers' tablets (G-34). A device registers once under a name and keeps its key; a group sent to it comes with a
 * token that lasts until the group is taken back, archived or replaced by another. The key only says what is sent, the
 * token opens the group.
 */
final readonly class Tablets
{
    /** A tablet asks every half a minute; one that has not for this long is asleep or gone */
    private const string ONLINE = '-90 seconds';

    public function __construct(
        private TabletRepository $repository,
        private GroupChanges     $changes,
        private EventService     $events,
    ) {
    }

    /**
     * @return array{id:int,name:string,key:string} The key is told once
     */
    public function register(string $name): array {
        $key = bin2hex(random_bytes(32));
        $id = $this->repository->insert($name, hash('sha256', $key));
        $this->changed($id);

        return ['id' => $id, 'name' => $name, 'key' => $key];
    }

    /**
     * The device with this key, noted as seen.
     *
     * @throws GroupError When there is no such tablet (any more)
     */
    public function device(string $key): TabletRow {
        $row = ($key === '' ? null : $this->repository->bySecret(hash('sha256', $key)))
            ?? throw GroupError::access('unknown-tablet', lang('Tento tablet LAC nezná.', context: 'groups'));

        return $this->seen($row);
    }

    /**
     * The group a token opens.
     *
     * @throws GroupError When nothing is sent with this token (any more)
     */
    public function group(string $token): int {
        $row = $token === '' ? null : $this->repository->byToken($token);

        return ($row === null ? null : $this->seen($row)->groupId)
            ?? throw GroupError::access('not-sent', lang('Tato skupina už na tabletu není.', context: 'groups'));
    }

    /** @return list<Tablet> */
    public function all(): array {
        $online = new DateTimeImmutable(self::ONLINE);

        return array_map(
            static function (TabletRow $row) use ($online): Tablet {
                $shows = $row->groupActive;

                return new Tablet(
                    $row->id,
                    $row->name,
                    $shows ? $row->groupId : null,
                    $shows ? $row->groupName : null,
                    $row->seenAt->format(DateTimeInterface::ATOM),
                    $row->seenAt > $online,
                );
            },
            $this->repository->all(),
        );
    }

    /**
     * Show a group on a tablet, in place of what it shows now.
     *
     * @throws GroupError
     */
    public function send(int $groupId, int $tabletId): void {
        $this->repository->find($tabletId) !== null || throw GroupError::notFound();
        if ( ! $this->changes->open($groupId)->active) {
            throw GroupError::conflict('archived', lang('Skupina je v archivu.', context: 'groups'));
        }
        $this->repository->update($tabletId, ['group_id' => $groupId, 'token' => bin2hex(random_bytes(32))]);
        $this->changed($tabletId);
    }

    public function takeBack(int $tabletId): void {
        $this->repository->find($tabletId) !== null || throw GroupError::notFound();
        $this->repository->update($tabletId, ['group_id' => null, 'token' => null]);
        $this->changed($tabletId);
    }

    /** The group left: no tablet shows it any more */
    public function takeBackGroup(int $groupId): void {
        $this->announce($this->release($groupId));
    }

    /**
     * Take the group off its tablets without saying so yet, for a caller inside a transaction.
     *
     * @return list<int> The tablets that showed it, to be {@see self::announce()}d
     */
    public function release(int $groupId): array {
        return $this->repository->takeBack($groupId);
    }

    /** @param list<int> $tabletIds Tablets that show something else now */
    public function announce(array $tabletIds): void {
        foreach ($tabletIds as $tabletId) {
            $this->changed($tabletId);
        }
    }

    public function forget(int $tabletId): void {
        $this->repository->find($tabletId) !== null || throw GroupError::notFound();
        $this->repository->delete($tabletId);
        $this->changed($tabletId);
    }

    /** Note the device as seen; a group archived by another way (the old drawer) is taken off it */
    private function seen(TabletRow $row): TabletRow {
        $values = ['seen_at' => new DateTimeImmutable()];
        if ($row->token !== null && ! ($row->groupId !== null && $row->groupActive)) {
            $values += ['group_id' => null, 'token' => null];
            $this->repository->update($row->id, $values);
            $this->changed($row->id);

            return $this->repository->find($row->id) ?? throw GroupError::notFound();
        }
        $this->repository->update($row->id, $values);

        return $row;
    }

    private function changed(int $tabletId): void {
        $this->events->trigger('tablets', ['id' => $tabletId]);
    }
}
