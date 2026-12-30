<?php

declare(strict_types=1);

namespace App\Groups\Application;

use App\Game\Application\View\GameView;
use App\GameModels\Game\Game;
use App\Gate\Gate;
use App\Gate\Hiding\ResultsHiding;
use App\Groups\Infrastructure\GroupRepository;

/**
 * "Skrýt výsledky této skupiny" (G-37): the gate hides all games of such a group, the ones set to it and the ones with
 * one of its people, and no others. It ends by itself at 5:00; as with the gate's own switch, a game loaded before then
 * stays hidden while the gate shows it by itself.
 */
final readonly class GroupHiding
{
    public function __construct(
        private SessionGroupsSwitch $switch,
        private GroupRepository     $repository,
        private ResultsHiding       $gate,
    ) {
    }

    /**
     * Whether the gate keeps the results of the game hidden. Asked for by hand, they are hidden until 5:00 only.
     *
     * Session groups work over the unified tables only, so a legacy model is nobody's.
     *
     * @phpstan-ignore missingType.generics
     */
    public function hides(Game|GameView $game): bool {
        if ( ! $this->switch->enabled || ! $game instanceof GameView) {
            return false;
        }
        $manual = $game->getMeta()[Gate::MANUAL_RESULTS_GAME_META] ?? false;

        return $this->repository->resultsHidden(
            $game->domain->groupId,
            self::people($game),
            $manual ? null : ResultsHiding::loadTime($game),
        );
    }

    /**
     * The groups whose hiding has ended while the gate still hides the game it shows by itself: the "lingering" state of
     * the gate's own switch.
     *
     * @return list<array{id:int,name:string}>
     */
    public function lingering(): array {
        if ( ! $this->switch->enabled || ! $this->repository->hidingEnded()) {
            return [];
        }
        $game = $this->gate->currentGame();
        if ( ! $game instanceof GameView || $this->gate->announced($game->code)) {
            return [];
        }

        return $this->repository->endedSince($game->domain->groupId, self::people($game), ResultsHiding::loadTime($game));
    }

    /** @return list<int> Who of the groups' people played */
    private static function people(GameView $game): array {
        $people = [];
        foreach ($game->domain->players() as $player) {
            if ($player->rosterMemberId !== null) {
                $people[] = $player->rosterMemberId;
            }
        }

        return $people;
    }
}
