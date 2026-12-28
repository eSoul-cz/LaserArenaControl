<?php

declare(strict_types=1);

namespace App\Groups\Application;

use App\Groups\Domain\Distinction;
use App\Groups\Domain\MergeRevert;
use App\Groups\Domain\NameKey;
use App\Groups\Infrastructure\GroupRepository;
use App\Groups\Infrastructure\MemberRow;
use App\Groups\Infrastructure\MergeJournal;
use DateTimeImmutable;

/**
 * The people of a group. A name is a person's: an equal one is the same person unless the staff says otherwise. Every
 * method writes, inside {@see GroupChanges::change()}.
 *
 * @phpstan-type NewPerson array{name:string,code:string|null,label:string|null,stars:int|null,preferredVest:int|null,teamId:int|null,addedBy:string,free?:bool}
 * @phpstan-type PersonChanges array{name?:string,label?:string|null,code?:string|null,stars?:int|null,preferredVest?:int|null,paused?:bool,free?:bool,teamId?:int|null}
 */
final readonly class People
{
    public function __construct(
        private GroupRepository $repository,
        private Teams           $teams,
        private GroupDetails    $details,
        private MergeJournal    $merges,
    ) {
    }

    /**
     * @param list<NewPerson> $people
     * @param string          $sameName   `ask` refuses a name that is there, `same` takes it for the same person, `new`
     *                                    gives the second one a number ("Honza 2")
     * @param bool            $keepTheirs Stars, wished vest and team of somebody who is there already are left as they are
     *
     * @return list<int> The person of each entry, added or found
     * @throws GroupError
     */
    public function add(int $groupId, array $people, string $sameName = 'ask', bool $keepTheirs = false): array {
        /** @var list<array{name:string,entry:array{id:int}|array{new:int}}> $known */
        $known = [];
        /** @var array<string,array{id:int}|array{new:int}> $codes Who has which account */
        $codes = [];
        /** @var array<int,true> $withAccount Members that have one */
        $withAccount = [];
        $members = $this->members($groupId);
        foreach ($members as $member) {
            $known[] = ['name' => $member->displayName(), 'entry' => ['id' => $member->id]];
            if ($member->code !== null) {
                $codes[$member->code] = ['id' => $member->id];
                $withAccount[$member->id] = true;
            }
        }
        /** @var array<int,string> $accounts Accounts for members that have none yet */
        $accounts = [];

        // Who each entry is: a known person, or the index of a new one. Nothing is written before all names are clear.
        $entries = [];
        /** @var list<NewPerson> $new */
        $new = [];
        /** @var array<int,true> $creates Entries a new person is made of */
        $creates = [];
        foreach ($people as $index => $person) {
            if ($person['code'] !== null && isset($codes[$person['code']])) {
                $entries[$index] = $codes[$person['code']];
                continue;
            }
            $name = $person['name'];
            $label = $person['label'];
            $matches = self::named($known, MemberRow::display($name, $label));
            if ($matches !== []) {
                $suggestion = Distinction::suggest($name, array_column($known, 'name'));
                if ($sameName === 'ask') {
                    throw GroupError::conflict(
                        'same-name',
                        lang('Takové jméno už ve skupině je.', context: 'groups'),
                        [
                            'existing'   => array_column(array_column($matches, 'entry'), 'id'),
                            'suggestion' => $suggestion,
                            'index'      => $index,
                        ],
                    );
                }
                if ($sameName === 'same') {
                    $entry = $entries[$index] = $matches[0]['entry'];
                    // The same person, so the account that came with the name is theirs
                    if ($person['code'] !== null) {
                        if (isset($entry['new'])) {
                            if ($new[$entry['new']]['code'] === null) {
                                $new[$entry['new']]['code'] = $person['code'];
                                $codes[$person['code']] = $entry;
                            }
                        } elseif ( ! isset($withAccount[$entry['id']])) {
                            $accounts[$entry['id']] = $person['code'];
                            $withAccount[$entry['id']] = true;
                            $codes[$person['code']] = $entry;
                        }
                    }
                    continue;
                }
                [$name, $label] = self::split($suggestion);
            }
            $new[] = ['name' => $name, 'label' => $label] + $person;
            $entries[$index] = ['new' => count($new) - 1];
            $creates[$index] = true;
            $known[] = ['name' => MemberRow::display($name, $label), 'entry' => $entries[$index]];
            // Now, not once it is written: the same account may come again in this request
            if ($person['code'] !== null) {
                $codes[$person['code']] = $entries[$index];
            }
        }

        $ids = [];
        foreach ($new as $person) {
            $ids[] = $this->repository->insertMember(
                $groupId,
                $person['name'],
                $person['code'],
                $person['label'],
                $person['stars'],
                $person['preferredVest'],
                $person['free'] ?? false,
                $person['addedBy'],
            );
        }
        foreach ($accounts as $id => $code) {
            $this->repository->updateMember($id, ['code' => $code], []);
        }

        $result = [];
        $teams = [];
        $inTeam = $keepTheirs ? $this->teamOf($groupId) : [];
        foreach ($people as $index => $person) {
            $entry = $entries[$index];
            $id = isset($entry['new']) ? $ids[$entry['new']] : $entry['id'];
            $result[] = $id;
            // Who was in the group before this request: what they have stays, a customer only fills in what is missing
            $there = $keepTheirs && isset($entry['id']) ? $members[$id] : null;
            if ( ! isset($creates[$index])) {
                // What was said about somebody who is there already, or came earlier in this request
                $values = array_filter(
                    [
                        'stars'          => $there?->stars === null ? $person['stars'] : null,
                        'preferred_vest' => $there?->preferredVest === null ? $person['preferredVest'] : null,
                    ],
                    static fn (?int $value) => $value !== null,
                );
                $this->repository->updateMember($id, [], $values);
            }
            if ($person['teamId'] !== null && ($there === null || ! isset($inTeam[$id]))) {
                $teams[$person['teamId']][] = $id;
            }
        }
        if ($teams !== []) {
            $this->joinTeams($groupId, $teams);
        }

        return $result;
    }

    /**
     * @param PersonChanges $changes
     *
     * @throws GroupError
     */
    public function update(int $groupId, int $personId, array $changes): void {
        $members = $this->members($groupId);
        $person = $members[$personId] ?? throw GroupError::notFound();
        $others = array_diff_key($members, [$personId => true]);

        $member = [];
        $values = [];
        if (array_key_exists('name', $changes) || array_key_exists('label', $changes)) {
            $name = $changes['name'] ?? $person->name;
            $code = array_key_exists('code', $changes) ? $changes['code'] : $person->code;
            // A longer name than the typed ones is only the nickname of an account
            if ($code === null && $name !== $person->name && mb_strlen($name) > NameKey::MAX_LENGTH) {
                throw GroupError::invalid(lang('Zadejte jméno (nejvýše %d znaků).', context: 'groups', format: [NameKey::MAX_LENGTH]));
            }
            $label = array_key_exists('label', $changes) ? $changes['label'] : $person->label;
            $display = MemberRow::display($name, $label);
            if (NameKey::of($display) !== NameKey::of($person->displayName())) {
                $known = array_map(
                    static fn (MemberRow $other) => ['name' => $other->displayName(), 'entry' => ['id' => $other->id]],
                    array_values($others),
                );
                $matches = self::named($known, $display);
                if ($matches !== []) {
                    throw GroupError::conflict(
                        'same-name',
                        lang('Takové jméno už ve skupině je.', context: 'groups'),
                        [
                            'existing'   => array_column(array_column($matches, 'entry'), 'id'),
                            'suggestion' => Distinction::suggest($name, array_column($known, 'name')),
                        ],
                    );
                }
            }
            $member['name'] = $name;
            $values['label'] = $label;
        }
        if (array_key_exists('code', $changes)) {
            $taken = array_find($others, static fn (MemberRow $other) => $changes['code'] !== null && $other->code === $changes['code']);
            if ($taken !== null) {
                throw GroupError::conflict(
                    'code-taken',
                    lang('Tento účet už má ve skupině někdo jiný.', context: 'groups'),
                    ['existing' => [$taken->id]],
                );
            }
            $member['code'] = $changes['code'];
        }
        foreach (['stars' => 'stars', 'preferredVest' => 'preferred_vest'] as $key => $column) {
            if (array_key_exists($key, $changes)) {
                $values[$column] = $changes[$key];
            }
        }
        if (array_key_exists('paused', $changes)) {
            $values['paused_at'] = $changes['paused'] ? new DateTimeImmutable() : null;
        }
        if (array_key_exists('free', $changes)) {
            $values['free'] = (int) $changes['free'];
        }
        $this->repository->updateMember($personId, $member, $values);

        if (array_key_exists('teamId', $changes)) {
            $this->setTeam($groupId, $personId, $changes['teamId']);
        }
    }

    /**
     * @throws GroupError When the person played or paid already
     */
    public function delete(int $groupId, int $personId): void {
        isset($this->members($groupId)[$personId]) || throw GroupError::notFound();
        $playing = array_find(
            $this->details->currentGames(),
            static fn (array $current) => in_array($personId, $current['vests'], true),
        );
        if ($playing !== null || $this->repository->memberGames([$personId]) !== []) {
            throw GroupError::conflict('has-games', lang('Kdo už hrál, ve skupině zůstává.', context: 'groups'));
        }
        if (($this->repository->payments([$personId])[$personId] ?? []) !== []) {
            throw GroupError::conflict('has-payments', lang('Kdo už platil, ve skupině zůstává.', context: 'groups'));
        }
        $this->setTeam($groupId, $personId, null);
        $this->replaceInQueue($groupId, $personId, null);
        $this->repository->deleteMember($personId);
    }

    /**
     * Two entries are one person: their games, payments and team go to the one that stays. It writes the links of stored
     * games: inside {@see GroupChanges::change()} with `games`.
     *
     * @return string What takes the merge back, see {@see self::unmerge()}
     * @throws GroupError When both played in one game, or both are on the vests of a game that is loaded or running
     */
    public function merge(int $groupId, int $personId, int $into): string {
        $members = $this->members($groupId);
        $from = $members[$personId] ?? throw GroupError::notFound();
        $to = $members[$into] ?? throw GroupError::invalid(lang('Někdo z vybraných do skupiny nepatří.', context: 'groups'));
        if ($personId === $into) {
            throw GroupError::invalid(lang('Nejde sloučit člověka se sebou.', context: 'groups'));
        }

        $games = $this->repository->memberGames([$personId, $into]);
        $together = array_values(
            array_intersect(array_column($games[$personId] ?? [], 'code'), array_column($games[$into] ?? [], 'code')),
        );
        foreach ($this->details->currentGames() as $current) {
            if (in_array($personId, $current['vests'], true) && in_array($into, $current['vests'], true)) {
                $together[] = $current['game']->code;
            }
        }
        if ($together !== []) {
            throw GroupError::conflict(
                'same-game',
                lang('Oba hráli v jedné hře, jsou to dva lidé.', context: 'groups'),
                ['games' => $together],
            );
        }

        $before = $this->merges->capture($groupId, $personId, $into);
        $this->repository->relinkPlayers($personId, $into);

        $payments = $this->repository->payments([$personId, $into]);
        $paid = array_filter($payments[$into] ?? []);
        foreach ($payments[$personId] ?? [] as $code) {
            // A game paid twice stays paid for: it becomes a game paid ahead
            $this->repository->addPayment($into, $code !== null && in_array($code, $paid, true) ? null : $code);
        }

        // In two teams: the one that stays keeps its own. Otherwise it is one person under another id, in the teams that
        // play and in those that played: no team changes.
        $teamOf = $this->teamOf($groupId);
        if (isset($teamOf[$personId], $teamOf[$into]) && $teamOf[$personId][0] !== $teamOf[$into][0]) {
            $this->setTeam($groupId, $personId, null);
        }
        $this->repository->renameInTeams($personId, $into);
        $this->replaceInQueue($groupId, $personId, $into);
        foreach ($this->repository->openLoads() as $load) {
            /** @var array<int,int> $vests */
            $vests = json_decode((string) $load->vests, true, flags: JSON_THROW_ON_ERROR);
            if (in_array($personId, $vests, true)) {
                // A load that was not played after all may have both: one person is on one vest
                $vests = in_array($into, $vests, true)
                    ? array_filter($vests, static fn (int $id) => $id !== $personId)
                    : array_map(static fn (int $id) => $id === $personId ? $into : $id, $vests);
                $this->repository->updateLoad((string) $load->load_id, json_encode((object) $vests, JSON_THROW_ON_ERROR));
            }
        }

        $this->repository->updateMember(
            $into,
            [],
            array_filter(
                [
                    'stars'          => $to->stars ?? $from->stars,
                    'preferred_vest' => $to->preferredVest ?? $from->preferredVest,
                    'free'           => (int) ($to->free || $from->free),
                ],
                static fn (?int $value) => $value !== null,
            ),
        );
        foreach ($this->repository->distinctPairs($groupId) as [$first, $second]) {
            $other = match ($personId) {
                $first  => $second,
                $second => $first,
                default => null,
            };
            if ($other !== null && $other !== $into) {
                $this->repository->addDistinct($into, $other);
            }
        }
        $this->repository->deleteMember($personId);
        // The account moves once the other entry is gone: a code is one person's
        if ($to->code === null && $from->code !== null) {
            $this->repository->updateMember($into, ['code' => $from->code], []);
        }

        return $this->merges->record($groupId, $personId, $into, $before);
    }

    /**
     * Take the last merge of the group back, once and whole.
     *
     * @throws GroupError When there is nothing to take back by this, or what the merge touched changed since
     */
    public function unmerge(int $groupId, string $undo): void {
        match ($this->merges->revert($groupId, $undo)) {
            MergeRevert::Done    => null,
            MergeRevert::Gone    => throw GroupError::conflict('nothing-to-undo', lang('Toto sloučení už vrátit nejde.', context: 'groups')),
            MergeRevert::Changed => throw GroupError::conflict(
                'changed',
                lang('Skupina se od sloučení změnila, sloučení teď vrátit nejde.', context: 'groups'),
            ),
        };
    }

    /** The staff says two people with alike names are two */
    public function distinct(int $groupId, int $personId, int $from): void {
        $members = $this->members($groupId);
        isset($members[$personId]) || throw GroupError::notFound();
        if ( ! isset($members[$from]) || $from === $personId) {
            throw GroupError::invalid(lang('Někdo z vybraných do skupiny nepatří.', context: 'groups'));
        }
        $this->repository->addDistinct($personId, $from);
    }

    /**
     * @return array<int,MemberRow>
     */
    private function members(int $groupId): array {
        $members = [];
        foreach ($this->repository->members([$groupId]) as $member) {
            $members[$member->id] = $member;
        }

        return $members;
    }

    /**
     * @return array<int,array{int,list<int>}> The team of each person and its people
     */
    private function teamOf(int $groupId): array {
        $active = [];
        foreach ($this->repository->teams($groupId) as $team) {
            if ($team->retired_at === null) {
                $active[(int) $team->id] = true;
            }
        }
        $teamOf = [];
        foreach (array_intersect_key($this->repository->teamPeople($groupId), $active) as $teamId => $people) {
            foreach ($people as $personId) {
                $teamOf[$personId] = [$teamId, $people];
            }
        }

        return $teamOf;
    }

    private function setTeam(int $groupId, int $personId, ?int $teamId): void {
        $current = $this->teamOf($groupId)[$personId] ?? null;
        if (($current[0] ?? null) === $teamId) {
            return;
        }
        if ($teamId !== null) {
            // Whoever is wanted in one team leaves the others
            $this->joinTeams($groupId, [$teamId => [$personId]]);
        } elseif ($current !== null) {
            [$from, $people] = $current;
            $this->teams->move($groupId, [$from => array_values(array_diff($people, [$personId]))]);
        }
    }

    /**
     * @param array<int,list<int>> $joining People by the team they join
     */
    private function joinTeams(int $groupId, array $joining): void {
        $people = $this->repository->teamPeople($groupId);
        $active = [];
        foreach ($this->repository->teams($groupId) as $team) {
            if ($team->retired_at === null) {
                $active[(int) $team->id] = true;
            }
        }
        $wanted = [];
        foreach ($joining as $teamId => $ids) {
            if ( ! isset($active[$teamId])) {
                throw GroupError::invalid(lang('Takový tým ve skupině nehraje.', context: 'groups'));
            }
            $wanted[$teamId] = array_values(array_unique([...$people[$teamId] ?? [], ...$ids]));
        }
        $this->teams->move($groupId, $wanted);
    }

    private function replaceInQueue(int $groupId, int $personId, ?int $by): void {
        foreach ($this->repository->queue([$groupId], withLoaded: true) as $item) {
            /** @var list<array{color:int,teamId:int|null,people:list<int>}> $sides */
            $sides = json_decode((string) $item->sides, true, flags: JSON_THROW_ON_ERROR);
            $changed = false;
            // Who is in the game already does not come into it twice
            $new = $by !== null && in_array($by, array_merge(...array_column($sides, 'people')), true) ? null : $by;
            foreach ($sides as &$side) {
                if (in_array($personId, $side['people'], true)) {
                    $side['people'] = array_values(array_unique(array_filter(
                        array_map(static fn (int $id) => $id === $personId ? $new : $id, $side['people']),
                        static fn (?int $id) => $id !== null,
                    )));
                    $changed = true;
                }
            }
            unset($side);
            if ($changed) {
                $this->repository->updateQueue((int) $item->id, ['sides' => json_encode($sides, JSON_THROW_ON_ERROR)]);
            }
        }
    }

    /**
     * @param list<array{name:string,entry:array{id:int}|array{new:int}}> $known
     *
     * @return list<array{name:string,entry:array{id:int}|array{new:int}}> Those whose name is the same one
     */
    private static function named(array $known, string $name): array {
        $key = NameKey::of($name);

        return array_values(array_filter($known, static fn (array $person) => NameKey::of($person['name']) === $key));
    }

    /**
     * @return array{string,string|null} A suggested "Honza 2" as name and label
     */
    private static function split(string $suggestion): array {
        $space = mb_strrpos($suggestion, ' ');

        return $space === false
            ? [$suggestion, null]
            : [mb_substr($suggestion, 0, $space), mb_substr($suggestion, $space + 1)];
    }
}
