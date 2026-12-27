<?php

declare(strict_types=1);

namespace App\Groups\Http;

use App\GameModels\Vest;
use App\Http\Inertia\VuePageController;
use App\Models\System;
use App\Tools\Color;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

/** The page a customers' tablet keeps open: the public page until the operator sends it a group */
class TabletPageController extends VuePageController
{
    public function show(): ResponseInterface {
        $system = System::getDefault() ?? throw new RuntimeException('No active systems found');
        $names = $system->type->getTeamNames();
        $teams = [];
        foreach ($system->type->getColors() as $key => $color) {
            $teams[] = ['key' => (int) $key, 'color' => $color, 'textColor' => Color::getFontColor($color), 'defaultName' => $names[$key] ?? ''];
        }

        return $this->vuePage('public/Tablet', [
            'vests' => array_values(array_map(static fn (Vest $vest): int => (int) $vest->vestNum, Vest::getForSystem($system))),
            'teams' => $teams,
        ]);
    }
}
