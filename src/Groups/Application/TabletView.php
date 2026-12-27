<?php

declare(strict_types=1);

namespace App\Groups\Application;

use App\Groups\Application\View\GamePlayer;
use App\Groups\Application\View\GroupDetail;
use App\Groups\Application\View\GroupGame;
use App\Groups\Application\View\Person;
use App\Groups\Application\View\Team;

/**
 * What a customers' tablet is given of its group (G-27, G-42). Every field is named here, so that nothing new of the
 * staff's view reaches a tablet by itself: no payments, no free play, no strength of a person, no LaserLiga codes, no
 * other groups.
 */
final class TabletView
{
    /** @return array<string,mixed> */
    public static function of(GroupDetail $group): array {
        return [
            'id'          => $group->id,
            'name'        => $group->name,
            'state'       => $group->state,
            'revision'    => $group->revision,
            'games'       => $group->games,
            'persons'     => array_map(
                static fn (Person $person): array => [
                    'id'            => $person->id,
                    'name'          => $person->name,
                    'label'         => $person->label,
                    'displayName'   => $person->displayName,
                    'registered'    => $person->code !== null,
                    'stars'         => $person->stars,
                    'preferredVest' => $person->preferredVest,
                    'paused'        => $person->paused,
                    'teamId'        => $person->teamId,
                    'addedBy'       => $person->addedBy,
                    'played'        => $person->played,
                    'queued'        => $person->queued,
                    'playing'       => $person->playing,
                    'onTurn'        => $person->onTurn,
                    'round'         => $person->round,
                ],
                $group->persons,
            ),
            'teams'       => array_map(
                static fn (Team $team): array => [
                    'id'        => $team->id,
                    'name'      => $team->name,
                    'color'     => $team->color,
                    'people'    => $team->people,
                    'paused'    => $team->paused,
                    'fixed'     => $team->fixed,
                    'retired'   => $team->retired,
                    'continues' => $team->continues,
                    'games'     => $team->games,
                    'sort'      => $team->sort,
                ],
                $group->teams,
            ),
            'gamesPlayed' => array_map(
                static fn (GroupGame $game): array => [
                    'code'    => $game->code,
                    'number'  => $game->number,
                    'start'   => $game->start,
                    'state'   => $game->state,
                    'mode'    => $game->mode,
                    'solo'    => $game->solo,
                    'sides'   => $game->sides,
                    'players' => array_map(
                        static fn (GamePlayer $player): array => [
                            'name'     => $player->name,
                            'personId' => $player->personId,
                            'color'    => $player->color,
                            'score'    => $player->score,
                            'position' => $player->position,
                        ],
                        $game->players,
                    ),
                ],
                $group->gamesPlayed,
            ),
            'queue'       => $group->queue,
            'suggestion'  => $group->suggestion,
            'rotation'    => $group->rotation,
        ];
    }
}
