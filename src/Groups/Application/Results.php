<?php

declare(strict_types=1);

namespace App\Groups\Application;

use App\Game\Application\Edit\EditedGame;
use App\Game\Application\Edit\EditRefusal;
use App\Game\Application\Edit\EditRefused;
use App\Game\Application\Edit\HandResults;
use App\Game\Application\Edit\StoredGameEdits;
use App\Game\Application\Query\StoredGame;
use App\Groups\Application\View\GroupDetail;
use App\Groups\Infrastructure\GroupRepository;
use App\Groups\Infrastructure\MemberRow;

/**
 * A result of a game given to another person of the group, or two swapped. The result takes the person's name and
 * account, so the results, LaserLiga and what is to be paid follow.
 */
final readonly class Results
{
    public function __construct(
        private GroupChanges    $changes,
        private GroupDetails    $details,
        private GroupRepository $repository,
        private GameLinks       $links,
        private StoredGameEdits $edits,
    ) {
    }

    /**
     * @param array<int,int|null> $assignments Person by vest, null for nobody
     *
     * @throws GroupError
     */
    public function assign(int $groupId, string $code, array $assignments): GroupDetail {
        $this->changes->open($groupId);
        $revisions = [];
        try {
            // The group is locked before the game and its people are read
            $locked = function () use ($groupId, $code): string {
                $this->repository->lock($groupId);
                return $code;
            };
            $this->edits->edit($locked, function (StoredGame $stored) use ($groupId, $assignments, &$revisions): EditedGame {
                $game = $stored->game;
                $members = [];
                foreach ($this->repository->members([$groupId]) as $member) {
                    $members[$member->id] = $member;
                }
                $before = array_values(array_filter(array_map(static fn ($player) => $player->rosterMemberId, $game->players())));
                if ($game->groupId !== $groupId && array_intersect($before, array_keys($members)) === []) {
                    throw GroupError::notFound();
                }
                $users = $this->repository->users(
                    array_values(array_filter(array_map(static fn (MemberRow $member) => $member->code, $members))),
                );
                $byHand = HandResults::people($game);
                foreach ($assignments as $vest => $personId) {
                    $player = $game->player($vest)
                        ?? throw GroupError::invalid(lang('Na této vestě ve hře nikdo nehrál.', context: 'groups'));
                    $person = $personId === null ? null : $members[$personId]
                        ?? throw GroupError::invalid(lang('Někdo z vybraných do skupiny nepatří.', context: 'groups'));
                    $was = [$player->rosterMemberId, $player->userId, $player->name];
                    $player->rosterMemberId = $person?->id;
                    $player->userId = $person?->code === null ? null : $users[$person->code] ?? null;
                    if ($person !== null) {
                        $player->name = mb_substr($person->displayName(), 0, 50);
                    }
                    // "Nobody" is the staff's word also for a vest nobody was linked to
                    if ($person === null || $was !== [$player->rosterMemberId, $player->userId, $player->name]) {
                        $byHand[$vest] = $person !== null;
                    }
                }
                HandResults::setPeople($game, $byHand);
                $after = array_values(array_filter(array_map(static fn ($player) => $player->rosterMemberId, $game->players())));
                if (count($after) !== count(array_unique($after))) {
                    throw GroupError::conflict('same-game', lang('Jeden člověk nemůže ve hře hrát dvakrát.', context: 'groups'));
                }
                foreach ($this->repository->sessionGroups($game->groupId, [...$before, ...$after]) as $touched) {
                    $revisions[$touched] = $this->repository->touch($touched);
                }

                return new EditedGame($game);
            });
        } catch (EditRefused $e) {
            throw match ($e->reason) {
                EditRefusal::GameNotFound => GroupError::notFound(),
                EditRefusal::Busy         => GroupError::conflict('busy', lang('Hra se právě ukládá, zkuste to znovu.', context: 'groups')),
                default                   => $e,
            };
        }
        $this->links->publish($revisions);

        return $this->details->detail($groupId);
    }
}
