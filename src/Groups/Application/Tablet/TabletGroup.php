<?php

declare(strict_types=1);

namespace App\Groups\Application\Tablet;

use App\Groups\Application\View\GroupDetail;

/**
 * The group as a customers' tablet is given it (G-27, G-42). The classes of this namespace are everything a tablet is
 * ever answered with: a field is here because the tablet shows it or writes against it, and nothing of the staff's view
 * reaches it by itself.
 */
final readonly class TabletGroup
{
    /**
     * @param list<TabletPerson> $persons
     * @param list<TabletTeam>   $teams
     * @param list<TabletGame>   $gamesPlayed
     * @param list<TabletQueued> $queue
     * @param array{round:int}   $rotation
     */
    public function __construct(
        public int               $id,
        public string            $name,
        public int               $revision,
        public array             $persons,
        public array             $teams,
        public array             $gamesPlayed,
        public array             $queue,
        public ?TabletSuggestion $suggestion,
        public array             $rotation,
        public bool              $phone,
    ) {
    }

    public static function of(GroupDetail $group): self {
        return new self(
            $group->id,
            $group->name,
            $group->revision,
            array_map(TabletPerson::of(...), $group->persons),
            array_map(TabletTeam::of(...), $group->teams),
            array_map(TabletGame::of(...), $group->gamesPlayed),
            array_map(TabletQueued::of(...), $group->queue),
            $group->suggestion === null ? null : TabletSuggestion::of($group->suggestion),
            ['round' => $group->rotation['round']],
            $group->phone,
        );
    }
}
