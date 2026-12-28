<?php

declare(strict_types=1);

namespace App\Groups\Application;

use App\Groups\Application\View\GroupDetail;
use App\Groups\Application\View\Person;
use App\Groups\Application\View\QueuedGame;
use App\Groups\Application\View\Team;
use Closure;

/**
 * The operator's version holds (G-36): a tablet says what it saw of the thing it changes, and the change is refused when
 * that is no longer so. Another field of the same person or team, or another thing, does not stand in the way. Asked
 * inside the write, so that nothing moves between the look and the change.
 */
final readonly class OperatorWins
{
    public function __construct(private GroupDetails $details) {
    }

    /**
     * @param array<string,mixed> $changes What is to be set
     * @param array<string,mixed> $was     The same keys as the tablet showed them
     *
     * @throws GroupError
     */
    public function person(int $groupId, int $personId, array $changes, array $was): void {
        $person = array_find($this->detail($groupId)->persons, static fn ($person) => $person->id === $personId)
            ?? throw GroupError::notFound();
        self::unchanged($changes, $was, [
            'name'          => $person->displayName,
            'stars'         => $person->stars,
            'preferredVest' => $person->preferredVest,
            'paused'        => $person->paused,
            'teamId'        => $person->teamId,
        ]);
    }

    /**
     * @param array<string,mixed> $changes
     * @param array<string,mixed> $was
     *
     * @throws GroupError
     */
    public function team(int $groupId, int $teamId, array $changes, array $was): void {
        $team = $this->teamOf($this->detail($groupId), $teamId);
        self::unchanged($changes, $was, ['name' => $team->name, 'color' => $team->color, 'paused' => $team->paused]);
    }

    /**
     * A team is removed only as the tablet showed it, and not one of a game the operator prepared.
     *
     * @param list<int> $people Who the tablet saw in the team it removes
     *
     * @throws GroupError
     */
    public function removedTeam(int $groupId, int $teamId, string $name, array $people): void {
        $group = $this->detail($groupId);
        $team = $this->teamOf($group, $teamId);
        ($team->name === $name && self::same($people, $team->people)) || throw self::refused();
        self::notPrepared($group, static fn (array $side): bool => $side['teamId'] === $teamId);
    }

    /**
     * A person is removed only as the tablet showed them.
     *
     * @param array{name:string,stars:int|null,preferredVest:int|null,paused:bool,teamId:int|null} $was
     *
     * @throws GroupError
     */
    public function removedPerson(int $groupId, int $personId, array $was): void {
        $group = $this->detail($groupId);
        $person = array_find($group->persons, static fn (Person $person) => $person->id === $personId)
            ?? throw GroupError::notFound();
        $now = [
            'name'          => $person->displayName,
            'stars'         => $person->stars,
            'preferredVest' => $person->preferredVest,
            'paused'        => $person->paused,
            'teamId'        => $person->teamId,
        ];
        $was === $now || throw self::refused();
        self::notPrepared($group, static fn (array $side): bool => in_array($personId, $side['people'], true));
    }

    /**
     * People taken into a new team.
     *
     * @param array<int,int|null> $was The team the tablet saw each of them in
     *
     * @throws GroupError
     */
    public function membership(int $groupId, array $was): void {
        $teams = array_column($this->detail($groupId)->persons, 'teamId', 'id');
        foreach ($was as $personId => $teamId) {
            (array_key_exists($personId, $teams) && $teams[$personId] === $teamId) || throw self::refused();
        }
    }

    /**
     * Dividing moves everybody: all the teams must be as the tablet saw them.
     *
     * @param array<int,list<int>> $was The people of the teams, by team
     *
     * @throws GroupError
     */
    public function division(int $groupId, array $was): void {
        $teams = array_filter($this->detail($groupId)->teams, static fn (Team $team) => ! $team->retired);
        count($teams) === count($was) || throw self::refused();
        foreach ($teams as $team) {
            (isset($was[$team->id]) && self::same($was[$team->id], $team->people)) || throw self::refused();
        }
    }

    /** @throws GroupError */
    public function name(int $groupId, string $was): void {
        $this->detail($groupId)->name === $was || throw self::refused();
    }

    /**
     * A tablet removes only what a tablet prepared, and only while the operator has not loaded or removed it.
     *
     * @throws GroupError
     */
    public function removable(int $groupId, int $itemId): void {
        array_any($this->detail($groupId)->queue, static fn (QueuedGame $item) => $item->id === $itemId && $item->addedBy === 'tablet')
            || throw self::refused();
    }

    private function detail(int $groupId): GroupDetail {
        return $this->details->detail($groupId);
    }

    private function teamOf(GroupDetail $group, int $teamId): Team {
        $team = array_find($group->teams, static fn (Team $team) => $team->id === $teamId)
            ?? throw self::refused();

        return $team->retired ? throw self::refused() : $team;
    }

    /**
     * @param array<string,mixed> $changes
     * @param array<string,mixed> $was
     * @param array<string,mixed> $now
     */
    private static function unchanged(array $changes, array $was, array $now): void {
        foreach ($changes as $field => $value) {
            array_key_exists($field, $was)
                || throw GroupError::invalid(lang('Neplatná hodnota: %s', context: 'groups', format: ['was']));
            // Already so: a second tap before the first one's answer changes nothing
            $was[$field] === $now[$field] || $value === $now[$field] || throw self::refused();
        }
    }

    /**
     * What is in a game the operator prepared is not a tablet's to remove.
     *
     * @param Closure(array{color:int,teamId:int|null,people:list<int>}): bool $holds
     *
     * @throws GroupError
     */
    private static function notPrepared(GroupDetail $group, Closure $holds): void {
        foreach ($group->queue as $item) {
            if ($item->addedBy !== 'tablet' && array_any($item->sides, $holds)) {
                throw GroupError::conflict('staff', lang('Tohle upraví jen obsluha.', context: 'groups'));
            }
        }
    }

    /**
     * @param list<int> $first
     * @param list<int> $second
     */
    private static function same(array $first, array $second): bool {
        sort($first);
        sort($second);

        return $first === $second;
    }

    private static function refused(): GroupError {
        return GroupError::conflict('operator', lang('Obsluha to mezitím změnila, platí její verze.', context: 'groups'));
    }
}
