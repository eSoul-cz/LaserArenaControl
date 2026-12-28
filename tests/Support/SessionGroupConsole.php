<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Info;
use App\GameModels\Game\Lasermaxx\Evo5\Game;
use App\GameModels\Game\Lasermaxx\Evo5\Player;
use App\GameModels\Game\Lasermaxx\Evo5\Team;
use DateTimeImmutable;

/** A game on a console of the arena */
trait SessionGroupConsole
{
    /**
     * A game as the import left it on a console.
     *
     * @param array<int,array<int,string>> $sides Names by vest, by team colour
     */
    private function onConsole(string $state, string $loadId, array $sides): void {
        [$hash, $time] = explode('-', $loadId);
        $game = new Game();
        $game->fileTime = new DateTimeImmutable();
        $game->start = $state === 'started' ? new DateTimeImmutable() : null;
        $game->setMeta(['hash' => $hash, 'loadTime' => (int) $time]);
        foreach ($sides as $color => $players) {
            $team = new Team();
            $team->id = $color + 1;
            $team->color = $color;
            $team->name = 'Tým ' . $color;
            $game->teams->add($team);
            foreach ($players as $vest => $name) {
                $player = new Player();
                $player->id = $vest;
                $player->vest = $vest;
                $player->name = $name;
                $player->game = $game;
                $player->team = $team;
                $game->players->add($player);
            }
        }
        Info::set('evo5-game-loaded', null);
        Info::set('evo5-game-started', null);
        Info::set('evo5-game-' . $state, $game);
    }
}
