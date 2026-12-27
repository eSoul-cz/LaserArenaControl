<?php

declare(strict_types=1);

namespace App\Groups\Application;

use App\Game\Application\View\GameView;
use App\GameModels\Game\Game;
use App\Groups\Infrastructure\GroupRepository;

/**
 * "Skrýt výsledky této skupiny" (G-37): the gate hides all games of such a group, the ones set to it and the ones with
 * one of its people, and no others.
 */
final readonly class GroupHiding
{
    public function __construct(private SessionGroupsSwitch $switch, private GroupRepository $repository) {
    }

    /**
     * Session groups work over the unified tables only, so a legacy model is nobody's.
     *
     * @phpstan-ignore missingType.generics
     */
    public function hides(Game|GameView $game): bool {
        if ( ! $this->switch->enabled || ! $game instanceof GameView) {
            return false;
        }
        $people = [];
        foreach ($game->domain->players() as $player) {
            if ($player->rosterMemberId !== null) {
                $people[] = $player->rosterMemberId;
            }
        }

        return $this->repository->resultsHidden($game->domain->groupId, $people);
    }
}
