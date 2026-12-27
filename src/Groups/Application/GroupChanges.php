<?php

declare(strict_types=1);

namespace App\Groups\Application;

use App\Groups\Application\View\GroupDetail;
use App\Groups\Infrastructure\GroupMirror;
use App\Groups\Infrastructure\GroupRepository;
use App\Groups\Infrastructure\GroupRow;
use App\Services\EventService;
use Closure;
use Lsr\Db\Connection;
use Throwable;

/**
 * Every write of a group: one transaction, the writes of one group one after the other, a new revision and the event
 * that makes other windows read the group again.
 */
final readonly class GroupChanges
{
    public function __construct(
        private Connection      $db,
        private GroupRepository $repository,
        private GroupMirror     $mirror,
        private GroupAdoption   $adoption,
        private GroupDetails    $details,
        private EventService    $events,
    ) {
    }

    /**
     * The group, made a session group first when it is not one yet.
     *
     * @throws GroupError When there is no such group
     */
    public function open(int $groupId): GroupRow {
        $row = $this->repository->find($groupId) ?? throw GroupError::notFound();
        if ($row->adopted) {
            return $row;
        }
        $this->transaction(fn () => $this->adoption->adopt($row));
        $this->mirror->forget($groupId);

        return $this->repository->find($groupId) ?? throw GroupError::notFound();
    }

    /**
     * @param Closure(GroupRow): mixed $change
     *
     * @return GroupDetail The group after the change
     * @throws Throwable When nothing changed
     */
    public function change(int $groupId, Closure $change): GroupDetail {
        $group = $this->open($groupId);
        $revision = $this->transaction(function () use ($group, $change): int {
            $this->repository->lock($group->id);
            // Read again after the lock: another write may have changed it
            $change($this->repository->find($group->id) ?? throw GroupError::notFound());

            return $this->repository->touch($group->id);
        });
        $this->publish($groupId, $revision);

        return $this->details->detail($groupId);
    }

    /**
     * @template T
     *
     * @param Closure(): T $write
     *
     * @return T
     * @throws Throwable
     */
    public function transaction(Closure $write): mixed {
        $this->db->begin();
        try {
            $result = $write();
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollback();
            throw $e;
        }

        return $result;
    }

    /** After the commit of a write: forget what was cached and tell the other windows */
    public function publish(int $groupId, int $revision): void {
        $this->mirror->forget($groupId);
        $this->events->trigger('groups', ['id' => $groupId, 'revision' => $revision]);
    }
}
