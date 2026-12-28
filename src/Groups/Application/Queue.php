<?php

declare(strict_types=1);

namespace App\Groups\Application;

use App\Groups\Domain\DivideTeams;
use App\Groups\Domain\DivideWho;
use App\Groups\Domain\Rotation;
use App\Groups\Infrastructure\GroupRepository;
use DateTimeImmutable;
use InvalidArgumentException;
use Random\Randomizer;

/**
 * The prepared games of a group, in the order they are to be played. Every method writes, inside
 * {@see GroupChanges::change()}.
 *
 * @phpstan-type QueueSide array{color:int,teamId:int|null,people:list<int>}
 */
final readonly class Queue
{
    private Randomizer $randomizer;

    public function __construct(
        private GroupRepository $repository,
        private GroupDetails    $details,
        ?Randomizer             $randomizer = null,
    ) {
        $this->randomizer = $randomizer ?? new Randomizer();
    }

    /**
     * @param list<QueueSide> $sides A side of a team without people is the team's
     */
    public function add(int $groupId, string $origin, bool $solo, array $sides, string $addedBy, bool $first = false): void {
        $sorts = $this->sorts($groupId);
        $this->insert(
            $groupId,
            $origin,
            $solo,
            $this->sides($groupId, $sides),
            $addedBy,
            $sorts === [] ? 0 : ($first ? min($sorts) - 1 : max($sorts) + 1),
        );
    }

    /**
     * The next games of the rotation: who has waited longest plays first.
     *
     * @param list<int> $only Draw from these people alone, when any are named: the game the drawer suggested
     */
    public function generate(
        int    $groupId,
        int    $size,
        int    $games,
        bool   $solo,
        bool   $fair,
        string $addedBy = 'staff',
        array  $only = [],
    ): void {
        $detail = $this->details->detail($groupId);
        $people = [];
        $paused = [];
        $strength = [];
        foreach ($detail->persons as $person) {
            $people[] = $person->id;
            $strength[$person->id] = $person->strength;
            if ($person->paused || ($only !== [] && ! in_array($person->id, $only, true))) {
                $paused[] = $person->id;
            }
        }
        $played = [];
        foreach ($detail->gamesPlayed as $game) {
            $played[] = array_values(array_filter(array_map(static fn ($player) => $player->personId, $game->players)));
        }
        foreach ($detail->queue as $item) {
            $played[] = array_merge([], ...array_column($item->sides, 'people'));
        }
        try {
            $drawn = new Rotation($this->randomizer)->generate($people, $played, $size, $games, $paused);
        } catch (InvalidArgumentException) {
            throw GroupError::invalid(lang('Není z koho sestavit hru.', context: 'groups'));
        }

        $sorts = $this->sorts($groupId);
        $sort = $sorts === [] ? 0 : max($sorts) + 1;
        foreach ($drawn as $game) {
            $this->insert(
                $groupId,
                'rotation',
                $solo,
                $solo ? [['color' => 0, 'teamId' => null, 'people' => $game]] : $this->split($game, $strength, $fair),
                $addedBy,
                $sort++,
            );
        }
    }

    /**
     * @param list<int> $order The items in their new order; the ones not named keep theirs after them
     */
    public function reorder(int $groupId, array $order): void {
        $items = $this->repository->queue([$groupId]);
        $ids = array_map(static fn ($item) => (int) $item->id, $items);
        if (array_diff($order, $ids) !== []) {
            throw GroupError::notFound();
        }
        // The items change places among themselves: a loaded game that may come back keeps its own
        foreach (array_values(array_unique([...$order, ...$ids])) as $place => $id) {
            $this->repository->updateQueue($id, ['sort' => (int) $items[$place]->sort]);
        }
    }

    /**
     * @param list<QueueSide> $sides
     */
    public function update(int $groupId, int $itemId, array $sides): void {
        $this->requireItem($groupId, $itemId);
        $this->repository->updateQueue(
            $itemId,
            ['sides' => json_encode($this->sides($groupId, $sides), JSON_THROW_ON_ERROR)],
        );
    }

    public function delete(int $groupId, int $itemId): void {
        $this->requireItem($groupId, $itemId);
        $this->repository->deleteQueue($itemId);
    }

    /**
     * @param list<QueueSide> $sides
     */
    private function insert(int $groupId, string $origin, bool $solo, array $sides, string $addedBy, int $sort): void {
        $this->repository->insertQueue([
            'group_id'   => $groupId,
            'sort'       => $sort,
            'origin'     => $origin,
            'added_by'   => $addedBy,
            'solo'       => (int) $solo,
            'sides'      => json_encode($sides, JSON_THROW_ON_ERROR),
            'created_at' => new DateTimeImmutable(),
        ]);
    }

    /**
     * Two sides of the drawn people, fair by their strength or at random.
     *
     * @param list<int>        $people
     * @param array<int,float> $strength
     *
     * @return list<QueueSide>
     */
    private function split(array $people, array $strength, bool $fair): array {
        $strength = array_intersect_key($strength, array_flip($people));
        $teams = new DivideTeams($this->randomizer)
            ->plan($strength, [], DivideWho::All, (int) ceil(count($people) / 2), false, true, $fair)
            ->created;

        return array_map(
            static fn (int $color, array $side) => ['color' => $color, 'teamId' => null, 'people' => $side],
            array_keys($teams),
            $teams,
        );
    }

    /**
     * @param list<QueueSide> $sides
     *
     * @return list<QueueSide> Checked, the sides of teams filled with their people
     */
    private function sides(int $groupId, array $sides): array {
        $members = array_flip(array_map(static fn ($member) => $member->id, $this->repository->members([$groupId])));
        $teams = [];
        $teamPeople = $this->repository->teamPeople($groupId);
        foreach ($this->repository->teams($groupId) as $team) {
            if ($team->retired_at === null) {
                $teams[(int) $team->id] = $teamPeople[(int) $team->id] ?? [];
            }
        }
        $all = [];
        foreach ($sides as &$side) {
            if ($side['teamId'] !== null) {
                $team = $teams[$side['teamId']]
                    ?? throw GroupError::invalid(lang('Takový tým ve skupině nehraje.', context: 'groups'));
                $side['people'] = $side['people'] ?: $team;
            }
            array_push($all, ...$side['people']);
        }
        unset($side);
        if (
            $all === []
            || count($all) !== count(array_unique($all))
            || array_any($all, static fn (int $id) => ! isset($members[$id]))
        ) {
            throw GroupError::invalid(lang('Ve hře musí být lidé ze skupiny, každý jednou.', context: 'groups'));
        }

        return $sides;
    }

    /** @return list<int> Also of the games out of the line, so that no two share a place */
    private function sorts(int $groupId): array {
        return array_map(
            static fn ($item) => (int) $item->sort,
            $this->repository->queue([$groupId], withLoaded: true),
        );
    }

    private function requireItem(int $groupId, int $itemId): void {
        array_any($this->repository->queue([$groupId]), static fn ($item) => (int) $item->id === $itemId)
            || throw GroupError::notFound();
    }
}
