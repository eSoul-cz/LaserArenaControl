<?php

declare(strict_types=1);

namespace App\Groups\Application;

use App\Game\Application\Cutover\CutoverBaseline;
use App\Game\Application\GameWriteBusy;
use App\Game\Application\GameWriteLock;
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
        private GameWriteLock   $gameWrites,
        private CutoverBaseline $baseline,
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
        $this->adopt($row);

        return $this->repository->find($groupId) ?? throw GroupError::notFound();
    }

    /**
     * Make a session group of a group that is none yet.
     *
     * @param int|null $wait Seconds to wait for a game being written, {@see self::games()}
     *
     * @throws GroupError When a game is being written
     * @throws Throwable
     */
    public function adopt(GroupRow $group, ?int $wait = null): void {
        $this->games(function () use ($group): void {
            // In the same transaction, whoever takes the group over: what is made of the old group is nothing to enter
            // again after a way back to the old version
            if ($this->adoption->adopt($group)) {
                $this->baseline->adoptGroup($group->id);
            }
        }, $wait);
        $this->mirror->forget($group->id);
    }

    /**
     * @param Closure(GroupRow): mixed $change
     * @param bool                     $games  The change writes stored games or their links: see {@see self::games()}
     *
     * @return GroupDetail The group after the change
     * @throws Throwable When nothing changed
     */
    public function change(int $groupId, Closure $change, bool $games = false): GroupDetail {
        $this->write($groupId, $change, $games);

        return $this->details->detail($groupId);
    }

    /**
     * {@see self::change()} without reading the group afterwards.
     *
     * @param Closure(GroupRow): mixed $change
     *
     * @throws Throwable When nothing changed
     */
    public function write(int $groupId, Closure $change, bool $games = false): void {
        $group = $this->open($groupId);
        $write = function () use ($group, $change): int {
            $this->repository->lock($group->id);
            // Read again after the lock: another write may have changed it
            $change($this->repository->find($group->id) ?? throw GroupError::notFound());

            return $this->repository->touch($group->id);
        };
        $revision = $games ? $this->games($write) : $this->transaction($write);
        $this->publish($groupId, $revision);
    }

    /**
     * One transaction that no import or edit of a game runs beside: they write a game as they read it, so a link to a
     * person written meanwhile would be lost. Taken before the lock of a group, as the import takes them.
     *
     * @template T
     *
     * @param Closure(): T $write
     * @param int|null     $wait  Seconds to wait for the other write; null: as long as an edit of a game waits
     *
     * @return T
     * @throws GroupError When the other write takes too long
     * @throws Throwable
     */
    public function games(Closure $write, ?int $wait = null): mixed {
        try {
            return $this->gameWrites->write($write, $wait);
        } catch (GameWriteBusy) {
            throw GroupError::conflict('busy', lang('Hra se právě ukládá, zkuste to znovu.', context: 'groups'));
        }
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
