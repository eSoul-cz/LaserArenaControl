<?php

declare(strict_types=1);

namespace App\Gate\Screens\Results;

use App\Core\App;
use App\Exceptions\GameModeNotFoundException;
use App\Game\Application\View\GameView;
use App\Game\Application\View\ModeView;
use App\GameModels\Game\Game;
use App\GameModels\Game\GameModes\CustomResultsMode;
use App\Gate\Hiding\ResultsHiding;
use App\Gate\Screens\GateScreen;
use App\Gate\Settings\GateSettings;
use App\Gate\Settings\ResultsSettings;
use App\Groups\Application\GroupHiding;
use Exception;
use Lsr\Core\Requests\Dto\ErrorResponse;
use Lsr\Core\Templating\Latte;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Throwable;

class ResultsScreen extends GateScreen implements ResultsScreenInterface
{
    use WithResultsSettings;

    private ?ResultsScreenInterface $childScreen = null;

    public function __construct(
        Latte                          $latte,
        private readonly ResultsHiding $hiding,
        private readonly GroupHiding   $groups,
    ) {
        parent::__construct($latte);
    }

    /**
     * @inheritDoc
     */
    public static function getName(): string {
        return lang('Výsledky ze hry', context: 'screens', domain: 'gate');
    }

    public static function getDescription(): string {
        return lang(
            'Obrazovka zobrazující výsledky z her. Automaticky vybírá zobrazení podle herního módu.',
            context: 'screens.description',
            domain: 'gate',
        );
    }

    /**
     * @inheritDoc
     */
    public static function getSettingsForm(): string {
        return 'gate/settings/resultsWithHidden.latte';
    }

    /**
     * @inheritDoc
     */
    public static function buildSettingsFromForm(array $data): GateSettings {
        return ResultsSettings::fromForm($data);
    }

    /**
     * The results screen of the game's mode is chosen for the game being set.
     *
     * @phpstan-ignore missingType.generics
     */
    public function setGame(Game|GameView|null $game): GateScreen {
        $this->childScreen = null;
        return parent::setGame($game);
    }

    public function isActive(): bool {
        $game = $this->game;
        if ( ! isset($game)) {
            return false;
        }

        try {
            return $this->getChildScreen()->isActive();
        } catch (GameModeNotFoundException) {
            return false;
        }
    }

    /**
     * Get the correct child screen based on the current Game being displayed.
     *
     * Checks the game type and game mode for custom ones.
     *
     * @pre  Game must be set.
     * @post Child screen is initialized. (Game and settings are set)
     *
     * @return ResultsScreenInterface
     * @throws GameModeNotFoundException
     */
    private function getChildScreen(): ResultsScreenInterface {
        if (isset($this->childScreen)) {
            return $this->childScreen;
        }
        $game = $this->game;

        if ( ! isset($game)) {
            throw new RuntimeException('Game must be set.');
        }

        // Hidden by the gate's switch, or, until they are announced, by the flag a game was loaded with or by its group
        $own = ($game->getMeta()['resultsHidden'] ?? false) || $this->groups->hides($game);
        if (($own && ! $this->hiding->announced($game->code)) || $this->hiding->hides($game)) {
            $childScreen = App::getService('gate.screens.results.hidden');
            assert($childScreen instanceof ResultsHiddenScreen);
            $childScreen->setSettings($this->getSettings())->setReloadTime(null)->setGame($game)->setParams($this->params);
            $this->childScreen = $childScreen;
            return $this->childScreen;
        }

        $this->childScreen = $this->modeScreen($game);

        $this->childScreen->setSettings($this->getSettings())
            ->setReloadTime(null)
            ->setGame($game)
            ->setParams($this->params);

        return $this->childScreen;
    }

    /**
     * The results screen of the game's mode, the basic one for a mode without its own.
     *
     * @phpstan-ignore missingType.generics
     */
    public function modeScreen(Game|GameView $game): ResultsScreenInterface&GateScreen {
        $mode = $game->mode;
        if ($mode instanceof CustomResultsMode) {
            /** @var class-string<ResultsScreenInterface&GateScreen> $screenClass */
            $screenClass = $mode->getCustomGateScreen();
            if (class_exists($screenClass)) {
                /** @var ResultsScreenInterface&GateScreen $screen */
                $screen = App::getService($screenClass::getDiKey());
                return $screen;
            }
        }

        // Default to basic rankable
        /** @var 'evo5'|'evo6'|'laserforce'|string $system */
        $system = $game::SYSTEM;
        $screen = match ($system) {
            'evo5', 'evo6' => App::getService('gate.screens.results.lasermaxx.rankable'),
            default => throw new Exception('Cannot find results screen for system ' . $system),
        };
        assert($screen instanceof ResultsScreenInterface && $screen instanceof GateScreen);
        return $screen;
    }

    /**
     * @inheritDoc
     */
    public static function getDiKey(): string {
        return 'gate.screens.results';
    }

    /**
     * @inheritDoc
     */
    public function run(): ResponseInterface {
        $game = $this->game;

        if ( ! isset($game)) {
            return $this->respond(new ErrorResponse('Cannot show screen without game.'), 412);
        }

        try {
            /** @var ResultsScreenInterface&GateScreen $screen */
            $screen = $this->getChildScreen();
        } catch (Throwable $e) {
            return $this->respond(new ErrorResponse('An error occured', exception: $e), 500);
        }

        // The header names the legacy class of the mode, also for a view of the game
        $legacyMode = $game->mode instanceof ModeView ? $game->mode->mode : $game->mode;
        return $screen->run()
            ->withAddedHeader('X-Screen', $screen::getDiKey() . ' - ' . $screen::class)
            ->withAddedHeader(
                'X-GameMode',
                $legacyMode === null ? 'Unknown' :
                    $legacyMode->getName() . ' - ' . $legacyMode::class,
            )
            ->withAddedHeader(
                'X-GameMode-CustomResults',
                $game->mode instanceof CustomResultsMode ? 'Yes' : 'No',
            );
    }
}
