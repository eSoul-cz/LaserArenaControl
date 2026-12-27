<?php

declare(strict_types=1);

namespace App\Groups\Application;

use App\CQRS\CommandResponses\ClearGroupsCommandResponse;
use App\Groups\Infrastructure\GroupMirror;
use App\Groups\Infrastructure\GroupRepository;
use App\Groups\Infrastructure\GroupRow;
use App\Groups\Infrastructure\MemberRow;
use DateTimeImmutable;

/**
 * The clearing up of groups with the session groups on: a group leaves the drawer 12 hours after its last game, or its
 * last change when it has none; a group without people and games is deleted a day after it was made. A group a table or
 * a tournament holds is never deleted.
 */
final readonly class ClearSessionGroups
{
    private const string ARCHIVE_AFTER = '-12 hours';
    private const string DELETE_EMPTY_AFTER = '-24 hours';

    public function __construct(
        private GroupRepository $repository,
        private GroupMirror     $mirror,
        private GroupAdoption   $adoption,
        private GroupChanges    $changes,
    ) {
    }

    public function clear(ClearGroupsCommandResponse $response): void {
        $archiveBefore = new DateTimeImmutable(self::ARCHIVE_AFTER);
        $deleteBefore = new DateTimeImmutable(self::DELETE_EMPTY_AFTER);
        $groups = $this->repository->active();
        $ids = array_map(static fn (GroupRow $group) => $group->id, $groups);
        $people = array_count_values(
            array_map(static fn (MemberRow $member) => $member->groupId, $this->repository->members($ids)),
        );
        $games = $this->repository->groupGames($ids);
        $held = array_flip($this->repository->heldGroups());

        foreach ($groups as $group) {
            if ( ! isset($people[$group->id]) && ! isset($games[$group->id])) {
                if ($group->createdAt < $deleteBefore && ! isset($held[$group->id])) {
                    $this->changes->transaction(fn () => $this->mirror->delete($group->id));
                    $this->mirror->forget($group->id);
                    $response->deleted++;
                }
                continue;
            }
            if (($group->lastActivity ?? $group->createdAt) >= $archiveBefore) {
                continue;
            }
            $revision = $this->changes->transaction(function () use ($group, $held): ?int {
                // A group of the old drawer is in the archive of the new one only as a session group
                if ( ! $group->adopted && ! isset($held[$group->id])) {
                    $this->adoption->adopt($group);
                }
                $this->mirror->setActive($group->id, false);
                return $group->adopted || ! isset($held[$group->id]) ? $this->repository->bump($group->id) : null;
            });
            if ($revision === null) {
                $this->mirror->forget($group->id);
            } else {
                $this->changes->publish($group->id, $revision);
            }
            $response->hidden++;
        }
    }
}
