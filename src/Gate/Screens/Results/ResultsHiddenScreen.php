<?php

declare(strict_types=1);

namespace App\Gate\Screens\Results;

use App\Core\Info;
use App\Game\Application\View\GameView;
use App\GameModels\Game\Game;
use App\Gate\Screens\GateScreen;
use App\Gate\Settings\GateSettings;
use App\Gate\Settings\HiddenResultsStyle;
use App\Gate\Settings\ResultsSettings;
use Lsr\Core\Requests\Dto\ErrorResponse;
use Psr\Http\Message\ResponseInterface;

/**
 * Shown instead of hidden results, in one of the styles of {@see HiddenResultsStyle}. The animated ones hold the
 * game's real data behind made-up numbers; the blacked-out one holds who played and nothing of how; the podium
 * holds nothing of the game.
 */
class ResultsHiddenScreen extends AbstractResultsScreen
{
    /**
     * @inheritDoc
     */
    public static function getName(): string {
        return lang('Skryté výsledky', context: 'screens', domain: 'gate');
    }

    public static function getDescription(): string {
        return lang(
            'Obrazovka zobrazí jen zprávu, že výsledky jsou skryté.',
            context: 'screens.description',
            domain: 'gate',
        );
    }

    /**
     * @inheritDoc
     */
    public static function getDiKey(): string {
        return 'gate.screens.results.hidden';
    }

    public static function getSettingsForm(): string {
        return 'gate/settings/resultsWithHidden.latte';
    }

    public static function buildSettingsFromForm(array $data): GateSettings {
        return ResultsSettings::fromForm($data);
    }

    /**
     * @inheritDoc
     */
    public function run(): ResponseInterface {
        $game = $this->game;

        if ( ! isset($game)) {
            return $this->respond(new ErrorResponse('Cannot show screen without game.'), 412);
        }

        if ($this->reloadTime < 0) {
            $this->setReloadTime($this->getReloadTimer());
        }

        $settings = $this->getSettings();
        $board = $settings->hiddenStyle === HiddenResultsStyle::CLASSIFIED ? $this->board($game) : null;

        return $this->view(
            'gate/screens/results/hidden',
            [
                'game'         => $game,
                'mode'         => $game->mode,
                'hiddenStyle'  => $settings->hiddenStyle,
                'messageAfter' => $settings->messageAfter,
                'board'        => $board,
                'addJs'        => ['gate/resultsHidden.js'],
                'addCss'       => [
                    'gate/results.css',
                    ...($board === null ? [] : ['gate/resultsCSGO.css', 'gate/resultsZakladny.css']),
                    'gate/resultsHidden.css',
                ],
            ],
        );
    }

    /**
     * The regular results screen of the game's mode, as it opens before anything is counted.
     *
     * @phpstan-ignore missingType.generics
     */
    private function board(Game|GameView $game): OpeningBoard {
        $results = GateScreen::fresh(ResultsScreen::getDiKey());
        assert($results instanceof ResultsScreen);
        $screen = $results->modeScreen($game);
        $screen->setSettings($this->getSettings())->setReloadTime(null)->setGame($game)->setParams($this->params);
        // Rendering a screen takes the order to reload the gate's page, which is meant for the page shown
        $reload = Info::get('gate_force_reload', false);
        $board = OpeningBoard::of((string) $screen->run()->getBody());
        if ($reload) {
            Info::set('gate_force_reload', true);
        }
        return $board;
    }
}
