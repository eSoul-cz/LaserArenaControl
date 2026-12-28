<?php

declare(strict_types=1);

namespace App\Groups\Application;

use App\Groups\Domain\DividePlan;
use App\Groups\Domain\DivideTeams;
use App\Groups\Domain\DivideWho;
use App\Groups\Domain\TeamAction;
use App\Groups\Domain\TeamChange;
use App\Groups\Domain\TeamState;
use App\Groups\Infrastructure\DivisionJournal;
use App\Groups\Infrastructure\GroupRepository;
use DateTimeImmutable;
use Dibi\Row;
use Random\Randomizer;

/**
 * The teams of a group. A team is fixed with its first game: other people in it make a new team that continues it. Every
 * method but {@see self::plan()} writes, inside {@see GroupChanges::change()}.
 *
 * @phpstan-type PlannedTeam array{teamId:int|null,name:string,color:int,people:list<int>}
 * @phpstan-type Plan array{teams:list<PlannedTeam>,left:list<int>}
 */
final readonly class Teams
{
    /** The team colours of the game form every system has */
    private const int COLORS = 6;

    private Randomizer $randomizer;

    public function __construct(
        private GroupRepository $repository,
        private GroupDetails    $details,
        private DivisionJournal $divisions,
        ?Randomizer             $randomizer = null,
    ) {
        $this->randomizer = $randomizer ?? new Randomizer();
    }

    /**
     * @param list<int> $people
     *
     * @return int The new team
     */
    public function add(int $groupId, ?string $name, ?int $color, array $people, bool $first = false): int {
        $teams = $this->repository->teams($groupId);
        $this->requireMembers($groupId, $people);
        if ($people !== []) {
            // The new people leave their teams
            $this->move($groupId, [], $people);
            $teams = $this->repository->teams($groupId);
        }
        $sorts = array_map(static fn (Row $team): int => (int) $team->sort, $teams);
        $teamId = $this->repository->insertTeam([
            'group_id' => $groupId,
            'name'     => $name ?? self::defaultName(count($teams) + 1),
            'color'    => $color ?? self::freeColor($teams),
            'sort'     => $sorts === [] ? 0 : ($first ? min($sorts) - 1 : max($sorts) + 1),
        ]);
        $this->repository->setTeamPeople($teamId, $people);

        return $teamId;
    }

    /**
     * @param array{name?:string,color?:int,paused?:bool,people?:list<int>} $changes
     */
    public function update(int $groupId, int $teamId, array $changes): void {
        $team = $this->team($groupId, $teamId);
        if ($team->retired_at !== null) {
            throw GroupError::conflict('retired', lang('Tým už nehraje.', context: 'groups'));
        }
        $values = [];
        if (isset($changes['name'])) {
            $values['name'] = $changes['name'];
        }
        if (isset($changes['color'])) {
            $values['color'] = $changes['color'];
        }
        if (isset($changes['paused'])) {
            $values['paused_at'] = $changes['paused'] ? new DateTimeImmutable() : null;
        }
        if ($values !== []) {
            $this->repository->updateTeam($teamId, $values);
        }
        if (isset($changes['people'])) {
            $this->requireMembers($groupId, $changes['people']);
            $this->move($groupId, [$teamId => $changes['people']]);
        }
    }

    public function delete(int $groupId, int $teamId): void {
        $team = $this->team($groupId, $teamId);
        if ($team->fixed_at === null && ! isset($this->details->runningTeams()[$teamId])) {
            $this->repository->deleteTeam($teamId);
        } else {
            $this->repository->updateTeam($teamId, ['retired_at' => new DateTimeImmutable()]);
        }
        $this->requeue($groupId, [$teamId => null]);
    }

    /**
     * Put people into teams and out of others: a person is in one team only.
     *
     * @param array<int,list<int>> $wanted The people of the teams that are being set, by team id
     * @param list<int>            $taken    People going into teams that don't exist yet
     * @param string|null          $reloaded System of a console whose loaded game is being replaced
     *
     * @return array<int,int|null> What became of each team that left: the team that continues it, or null
     */
    public function move(int $groupId, array $wanted, array $taken = [], ?string $reloaded = null): array {
        $teams = [];
        foreach ($this->repository->teams($groupId) as $team) {
            $teams[(int) $team->id] = $team;
        }
        $replaced = [];
        $now = new DateTimeImmutable();
        foreach (TeamChange::plan($this->states($teams, $this->repository->teamPeople($groupId), $reloaded), $wanted, $taken) as $change) {
            $team = $teams[$change->teamId];
            switch ($change->action) {
                case TeamAction::Update:
                    $this->repository->setTeamPeople($change->teamId, $change->people);
                    break;
                case TeamAction::Replace:
                    $this->repository->updateTeam($change->teamId, ['retired_at' => $now]);
                    $new = $this->repository->insertTeam([
                        'group_id'          => $groupId,
                        'name'              => $team->name,
                        'color'             => $team->color,
                        'paused_at'         => $team->paused_at,
                        'sort'              => $team->sort,
                        'continues_team_id' => $change->teamId,
                    ]);
                    $this->repository->setTeamPeople($new, $change->people);
                    $replaced[$change->teamId] = $new;
                    break;
                case TeamAction::Retire:
                    $this->repository->updateTeam($change->teamId, ['retired_at' => $now]);
                    $replaced[$change->teamId] = null;
                    break;
            }
        }
        if ($replaced !== []) {
            $this->requeue($groupId, $replaced);
        }

        return $replaced;
    }

    /**
     * Split people into teams, without writing anything.
     */
    public function plan(int $groupId, DivideWho $who, int $size, bool $fill, bool $create, bool $fair): DividePlan {
        if ($size < 1 || ( ! $fill && ! $create)) {
            throw GroupError::invalid(lang('Neplatné zadání rozdělení.', context: 'groups'));
        }
        $detail = $this->details->detail($groupId);
        $strength = [];
        foreach ($detail->persons as $person) {
            $strength[$person->id] = $person->strength;
        }
        $teams = [];
        $paused = [];
        foreach ($detail->teams as $team) {
            if ( ! $team->retired) {
                $teams[] = new TeamState($team->id, $team->people, $team->fixed, $team->paused);
            }
        }
        foreach ($detail->persons as $person) {
            if ($person->paused) {
                $paused[] = $person->id;
            }
        }

        return new DivideTeams($this->randomizer)->plan($strength, $teams, $who, $size, $fill, $create, $fair, $paused);
    }

    /**
     * The teams a division makes or changes.
     *
     * @return Plan
     */
    public function describe(int $groupId, DividePlan $plan): array {
        $teams = $this->repository->teams($groupId);
        $byId = [];
        foreach ($teams as $team) {
            $byId[(int) $team->id] = $team;
        }
        $described = [];
        foreach ($plan->changed as $teamId => $people) {
            if (in_array($teamId, $plan->removed, true)) {
                continue;
            }
            $described[] = [
                'teamId' => $teamId,
                'name'   => (string) $byId[$teamId]->name,
                'color'  => (int) $byId[$teamId]->color,
                'people' => $people,
            ];
        }
        $colors = $teams;
        foreach ($plan->created as $i => $people) {
            $color = self::freeColor($colors);
            $colors[] = new Row(['color' => $color, 'retired_at' => null]);
            $described[] = [
                'teamId' => null,
                'name'   => self::defaultName(count($teams) + $i + 1),
                'color'  => $color,
                'people' => $people,
            ];
        }

        return ['teams' => $described, 'left' => $plan->noRoom];
    }

    /**
     * Write a division: the changed teams and the new ones.
     *
     * @return Plan What was made of it, with the new teams as planned
     */
    public function divide(int $groupId, DividePlan $plan): array {
        $described = $this->describe($groupId, $plan);
        $replaced = $this->move($groupId, $plan->changed, array_merge([], ...$plan->created));
        // Teams that never played and are left with nobody
        foreach ($plan->removed as $teamId) {
            $this->repository->deleteTeam($teamId);
        }
        if ($plan->removed !== []) {
            $this->requeue($groupId, array_fill_keys($plan->removed, null));
        }
        foreach ($described['teams'] as $i => $team) {
            if ($team['teamId'] === null) {
                $described['teams'][$i]['teamId'] = $this->add($groupId, $team['name'], $team['color'], $team['people']);
            } elseif ($team['people'] === []) {
                unset($described['teams'][$i]);
            } else {
                // A team that had played is another one now
                $described['teams'][$i]['teamId'] = $replaced[$team['teamId']] ?? $team['teamId'];
            }
        }
        $described['teams'] = array_values($described['teams']);

        return $described;
    }

    /**
     * Take the last division of the group back, once, while its teams are as the division left them.
     *
     * @throws GroupError When there is nothing to take back by this
     */
    public function undoDivision(int $groupId, string $undo): void {
        $playing = array_keys($this->details->runningTeams());
        if ( ! $this->divisions->revert($groupId, $undo, $playing)) {
            throw GroupError::conflict('nothing-to-undo', lang('Toto rozdělení už vrátit nejde.', context: 'groups'));
        }
    }

    /**
     * @param array<int,Row>       $teams
     * @param array<int,list<int>> $people
     *
     * @return list<TeamState> The teams that are not retired
     */
    private function states(array $teams, array $people, ?string $reloaded = null): array {
        $states = [];
        $running = $this->details->runningTeams($reloaded);
        foreach ($teams as $id => $team) {
            if ($team->retired_at === null) {
                $fixed = $team->fixed_at !== null || isset($running[$id]);
                $states[] = new TeamState($id, $people[$id] ?? [], $fixed, $team->paused_at !== null);
            }
        }

        return $states;
    }

    /**
     * Prepared games follow their teams.
     *
     * @param array<int,int|null> $replaced New team by old one, null when it is gone
     */
    private function requeue(int $groupId, array $replaced): void {
        $people = $this->repository->teamPeople($groupId);
        foreach ($this->repository->queue([$groupId], withLoaded: true) as $item) {
            /** @var list<array{color:int,teamId:int|null,people:list<int>}> $sides */
            $sides = json_decode((string) $item->sides, true, flags: JSON_THROW_ON_ERROR);
            $changed = false;
            foreach ($sides as &$side) {
                if ($side['teamId'] !== null && array_key_exists($side['teamId'], $replaced)) {
                    $side['teamId'] = $replaced[$side['teamId']];
                    if ($side['teamId'] !== null) {
                        $side['people'] = $people[$side['teamId']] ?? [];
                    }
                    $changed = true;
                }
            }
            unset($side);
            if ($changed) {
                $this->repository->updateQueue((int) $item->id, ['sides' => json_encode($sides, JSON_THROW_ON_ERROR)]);
            }
        }
    }

    private function team(int $groupId, int $teamId): Row {
        foreach ($this->repository->teams($groupId) as $team) {
            if ((int) $team->id === $teamId) {
                return $team;
            }
        }
        throw GroupError::notFound();
    }

    /**
     * @param list<int> $people
     */
    private function requireMembers(int $groupId, array $people): void {
        $members = array_map(static fn ($member) => $member->id, $this->repository->members([$groupId]));
        if (array_diff($people, $members) !== []) {
            throw GroupError::invalid(lang('Někdo z vybraných do skupiny nepatří.', context: 'groups'));
        }
    }

    public static function defaultName(int $number): string {
        return lang('Tým %d', context: 'groups', format: [$number]);
    }

    /**
     * @param list<Row> $teams
     */
    private static function freeColor(array $teams): int {
        $used = array_fill(0, self::COLORS, 0);
        foreach ($teams as $team) {
            if ($team->retired_at === null && isset($used[(int) $team->color])) {
                $used[(int) $team->color]++;
            }
        }
        asort($used);

        return (int) array_key_first($used);
    }
}
