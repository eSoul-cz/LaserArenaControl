<?php

declare(strict_types=1);

namespace App\Groups\Application;

use App\CQRS\CommandResponses\ClearGroupsCommandResponse;
use App\Groups\Infrastructure\GroupMirror;
use App\Groups\Infrastructure\GroupRepository;
use App\Groups\Infrastructure\GroupRow;
use App\Groups\Infrastructure\GroupSyncRepository;
use App\Groups\Infrastructure\MemberRow;
use DateTimeImmutable;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The clearing up of groups with the session groups on: a group leaves the drawer 12 hours after its last game, or its
 * last change when it has none; a group without people and games is deleted a day after its last change. A group with a
 * game loaded or running is left alone, and so is one a table or a tournament holds when it would be deleted.
 */
final readonly class ClearSessionGroups
{
    private const string ARCHIVE_AFTER = '-12 hours';
    private const string DELETE_EMPTY_AFTER = '-24 hours';

    public function __construct(
        private GroupRepository     $repository,
        private GroupMirror         $mirror,
        private GroupChanges        $changes,
        private GroupDetails        $details,
        private Tablets             $tablets,
        private GroupSyncRepository $sent,
    ) {
    }

    public function clear(ClearGroupsCommandResponse $response, LoggerInterface $logger): void {
        $archiveBefore = new DateTimeImmutable(self::ARCHIVE_AFTER);
        $deleteBefore = new DateTimeImmutable(self::DELETE_EMPTY_AFTER);
        $groups = $this->repository->active();
        $held = array_flip($this->repository->heldGroups());

        foreach ($groups as $group) {
            // Nothing happens to a group used lately: not looked at any further
            if (($group->lastActivity ?? $group->createdAt) >= $archiveBefore) {
                continue;
            }
            try {
                $this->group($group, isset($held[$group->id]), $archiveBefore, $deleteBefore, $response);
            } catch (Throwable $e) {
                // The next run tries it again; the other groups are cleared now
                $logger->error('Failed to clear group ' . $group->id . ': ' . $e->getMessage(), ['exception' => $e]);
            }
        }
    }

    /**
     * @throws Throwable
     */
    private function group(
        GroupRow                   $group,
        bool                       $held,
        DateTimeImmutable          $archiveBefore,
        DateTimeImmutable          $deleteBefore,
        ClearGroupsCommandResponse $response,
    ): void {
        // A group of the old drawer is in the archive of the new one only as a session group
        if ( ! $group->adopted && ! $held && $this->repository->groupGames([$group->id]) !== []) {
            $this->changes->adopt($group);
        }

        /** @var array{bool,int|null,list<int>}|null $done Whether it was deleted, its new revision when it has one, and its tablets */
        $done = $this->changes->transaction(function () use ($group, $held, $archiveBefore, $deleteBefore): ?array {
            // Looked at again once locked: somebody may be working with it since the groups were read
            if ( ! $this->repository->lock($group->id)) {
                return null;
            }
            $row = $this->repository->find($group->id);
            if ($row === null || ! $row->active) {
                return null;
            }
            $members = array_map(static fn (MemberRow $member) => $member->id, $this->repository->members([$row->id]));
            $empty = $members === [] && $this->repository->groupGames([$row->id]) === [];
            $before = $empty ? $deleteBefore : $archiveBefore;
            if (
                ($row->lastActivity ?? $row->createdAt) >= $before
                || $this->repository->loadedSince($row->id, $before)
                || $this->playing($row->id, $members)
            ) {
                return null;
            }
            if ($empty) {
                if ($held) {
                    return null;
                }
                // Before the group goes: the database forgets then which tablets showed it
                $tablets = $this->tablets->release($row->id);
                $this->mirror->delete($row->id);
                return [true, null, $tablets];
            }
            $this->mirror->setActive($row->id, false);
            $revision = null;
            if ($row->adopted) {
                $revision = $this->repository->bump($row->id);
                $this->sent->archivedByItself($row->id, $revision);
            }

            return [false, $revision, $this->tablets->release($row->id)];
        });
        if ($done === null) {
            return;
        }
        [$deleted, $revision, $tablets] = $done;
        if ($revision === null) {
            $this->mirror->forget($group->id);
        } else {
            $this->changes->publish($group->id, $revision);
        }
        // A tablet the group was sent to gives it back
        $this->tablets->announce($tablets);
        $deleted ? $response->deleted++ : $response->hidden++;
    }

    /**
     * @param list<int> $members
     */
    private function playing(int $groupId, array $members): bool {
        return array_any(
            $this->details->currentGames(),
            static fn (array $current) => $current['group'] === $groupId || array_intersect($current['vests'], $members) !== [],
        );
    }
}
