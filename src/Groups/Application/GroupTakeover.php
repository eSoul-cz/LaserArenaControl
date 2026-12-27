<?php

declare(strict_types=1);

namespace App\Groups\Application;

use App\Groups\Infrastructure\GroupRepository;
use Closure;
use Throwable;

/**
 * Takes the old groups over into session groups, with the same ids: the ones with games, except the groups of tables and
 * tournaments. Can be run again: what was taken over is left alone. A group that cannot be taken over is left as it was.
 */
final readonly class GroupTakeover
{
    public function __construct(
        private GroupRepository $repository,
        private GroupChanges    $changes,
    ) {
    }

    /**
     * @param Closure(int, string, Throwable|null): void $report Each group taken over, or why it was not
     *
     * @return array{list<int>, int} The groups taken over and how many failed
     */
    public function all(Closure $report): array {
        $skip = array_flip($this->repository->heldGroups());
        $ids = $this->repository->ids();
        $games = $this->repository->groupGames($ids);
        $taken = [];
        $failed = 0;
        foreach ($ids as $id) {
            if (isset($skip[$id]) || ! isset($games[$id])) {
                continue;
            }
            try {
                $group = $this->repository->find($id);
                if ($group === null || $group->adopted) {
                    continue;
                }
                $this->changes->adopt($group);
                $taken[] = $id;
                $report($id, $group->name, null);
            } catch (Throwable $e) {
                $failed++;
                $report($id, $group->name ?? '', $e);
            }
        }

        return [$taken, $failed];
    }
}
