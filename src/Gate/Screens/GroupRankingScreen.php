<?php

declare(strict_types=1);

namespace App\Gate\Screens;

use App\GameModels\Factory\GameFactory;
use App\Groups\Application\GroupDetails;
use App\Groups\Application\GroupError;
use App\Groups\Application\View\GroupDetail;
use Lsr\Core\Requests\Dto\ErrorResponse;
use Lsr\Core\Templating\Latte;
use Psr\Http\Message\ResponseInterface;

/**
 * The ranking of a session group, announced by the staff. It is no screen of a gate's settings (and so no service): the
 * gate shows it itself, for as long as it shows a game asked for by hand.
 */
final class GroupRankingScreen extends GateScreen
{
    private int $groupId = 0;

    private ?GroupDetail $group = null;

    public function __construct(Latte $latte, private readonly GroupDetails $details) {
        parent::__construct($latte);
    }

    public static function getName(): string {
        return lang('Pořadí skupiny', context: 'screens', domain: 'gate');
    }

    public static function getDiKey(): string {
        return 'gate.screens.group_ranking';
    }

    public function setGroup(int $groupId): self {
        $this->groupId = $groupId;
        $this->group = null;
        return $this;
    }

    /** Only a group that still exists and has something to announce */
    public function isActive(): bool {
        try {
            $this->group = $this->details->detail($this->groupId);
        } catch (GroupError) {
            return false;
        }

        return $this->group->ranking->people !== [];
    }

    public function run(): ResponseInterface {
        if ($this->group === null && ! $this->isActive()) {
            return $this->respond(new ErrorResponse('Cannot show screen without results.'), 412);
        }
        assert($this->group !== null);
        $ranking = $this->group->ranking;

        return $this->view('gate/screens/groupRanking', [
            'addCss'     => ['gate/groupRanking.css'],
            'screenHash' => $this->screenHash($this->group->name, $ranking),
            'groupName'  => $this->group->name,
            'ranking'    => $ranking,
            // The colours of the teams in the theme are by system
            'system'     => array_values(GameFactory::getSupportedSystems())[0] ?? 'evo5',
        ]);
    }
}
