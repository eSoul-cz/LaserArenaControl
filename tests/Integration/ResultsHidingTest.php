<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\App;
use App\Core\Info;
use App\GameModels\Game\Game;
use App\Gate\Hiding\HidingMode;
use App\Gate\Hiding\ResultsHiding;
use App\Gate\Models\GateScreenModel;
use App\Gate\Models\GateType;
use App\Gate\Screens\Results\ResultsScreen;
use App\Gate\Settings\HiddenResultsStyle;
use App\Gate\Settings\ResultsSettings;
use App\Models\SystemType;
use DateTimeImmutable;
use Lsr\Db\DB;
use Lsr\Orm\ModelRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\InProcessClient;
use Tests\Support\Pages\GateTypes;
use Tests\Support\Pages\PageProbe;
use Tests\Support\Pages\PageText;
use Tests\Support\Pages\PageWorld;
use Tests\Support\Pages\UsesPageWorld;

/**
 * The gate's switch to hide results, with stored games: what the gate shows, what the switch counts as a game, and what
 * of the results the hidden screens hold.
 *
 * Needs an installed database without games, made for tests, and Redis; run with `composer test:db`.
 */
final class ResultsHidingTest extends TestCase
{
    use UsesPageWorld {
        UsesPageWorld::tearDownAfterClass as destroyWorld;
    }

    private static ?GateTypes $gates = null;

    public static function tearDownAfterClass(): void {
        self::$gates?->destroy();
        self::$gates = null;
        self::destroyWorld();
    }

    /** @return array<string,string> */
    protected static function games(): array {
        return [
            'tma'      => 'evo5-0504013-pardubice-0271-3-s-tma-bm',
            'team'     => 'evo6-0602022-fs-0329-01-t-dm-bm',
            'duo'      => 'evo6-0602022-fs-0126-01-t-dm-13-bm',
            'survival' => 'evo6-0602022-fs-0115-04-t-survival-bm',
            'bases'    => 'evo6-0602022-fs-0303-05-zakladny-mz',
            'csgo'     => 'evo6-0602022-fs-0892-06-csgo',
        ];
    }

    protected function setUp(): void {
        parent::setUp();
        $this->world();
        self::$gates ??= GateTypes::create(['results']);
        PageWorld::idleArena();
    }

    protected function tearDown(): void {
        $this->hiding()->show();
        PageWorld::idleArena();
        parent::tearDown();
    }

    #[Group('golden')]
    #[Test]
    public function the_gate_hides_results_while_the_switch_is_on(): void {
        $this->showManually();

        self::assertStringNotContainsString('results.hidden', $this->screen()->headers['X-Screen']);
        $this->hiding()->hide(HidingMode::OPEN);
        self::assertStringContainsString('gate.screens.results.hidden', $this->screen()->headers['X-Screen']);
        $this->hiding()->show();
        self::assertStringNotContainsString('results.hidden', $this->screen()->headers['X-Screen']);
    }

    #[Group('golden')]
    #[Test]
    public function the_podium_holds_nothing_of_the_game(): void {
        $this->showManually();
        $game = $this->world()->game('tma');
        $secrets = [];
        foreach ($game->players as $player) {
            $secrets[] = $player->name;
            $secrets[] = number_format($player->score, 0, ',', "\u{a0}");
            $secrets[] = 'data-score="' . $player->score . '"';
        }
        foreach ($game->teams as $team) {
            $secrets[] = $team->name;
            $secrets[] = number_format($team->score, 0, ',', "\u{a0}");
        }
        $secrets = array_filter($secrets, static fn (string $secret): bool => strlen($secret) > 2);
        self::assertNotEmpty($secrets);
        $this->hiding()->hide(HidingMode::OPEN);

        try {
            foreach ([HiddenResultsStyle::PODIUM] as $style) {
                $this->configure(new ResultsSettings(hiddenStyle: $style, messageAfter: 5));
                $page = $this->screen();

                self::assertStringContainsString('gate.screens.results.hidden', $page->headers['X-Screen']);
                self::assertStringContainsString('hidden-' . $style->value, $page->body);
                $text = implode("\n", PageText::lines($page->document->body));
                foreach ($secrets as $secret) {
                    // Three digits alone turn up by chance in the source (asset versions, times)
                    if ( ! ctype_digit($secret)) {
                        self::assertStringNotContainsString($secret, $page->body, $style->value);
                    }
                    self::assertStringNotContainsString($secret, $text, $style->value);
                }
                // As a gate opens it: the whole page, with the layout's own variables.
                $whole = PageProbe::get('/gate/' . GateTypes::slug('results'));
                self::assertSame(200, $whole->status, $style->value);
                self::assertStringContainsString('hidden-' . $style->value, $whole->body);
                $text = implode("\n", PageText::lines($whole->document->body));
                foreach ($secrets as $secret) {
                    if ( ! ctype_digit($secret)) {
                        self::assertStringNotContainsString($secret, $whole->body, $style->value);
                    }
                    self::assertStringNotContainsString($secret, $text, $style->value);
                }
            }
        } finally {
            $this->configure(new ResultsSettings());
        }
    }

    /** @return iterable<string,array{string}> */
    public static function modes(): iterable {
        foreach (array_keys(self::games()) as $game) {
            yield $game => [$game];
        }
    }

    /**
     * The blacked-out screen opens with the players of the game's mode screen and nothing of how they did.
     */
    #[Group('golden')]
    #[Test]
    #[DataProvider('modes')]
    public function the_blacked_out_screen_of_every_mode_gives_away_who_played_and_nothing_else(string $name): void {
        $game = $this->world()->game($name);
        $secrets = [$game->code];
        foreach ($game->players as $player) {
            $secrets[] = number_format($player->score, 0, ',', "\u{a0}");
            $secrets[] = number_format($player->score, 0, ',', '&nbsp;');
        }
        foreach ($game->teams as $team) {
            $secrets[] = number_format($team->score, 0, ',', "\u{a0}");
        }
        Info::set('gate-game', $game);
        Info::set('gate-time', time());
        ModelRepository::clearInstances();
        $this->configure(new ResultsSettings(hiddenStyle: HiddenResultsStyle::CLASSIFIED));
        $this->hiding()->hide(HidingMode::OPEN);

        try {
            $page = $this->screen();

            $content = $page->document->body;
            self::assertNotNull($content);
            // The order of the rows' coming in would be the order of the results.
            self::assertStringNotContainsString('--delay', $page->body);
            // Every mode's screen says which game it is, so that a reload of the gate keeps it.
            self::assertMatchesRegularExpression('/results-game-\d+ results-hidden/', $page->body);
            foreach ($secrets as $secret) {
                if (strlen($secret) > 3) {
                    self::assertStringNotContainsString($secret, $page->body);
                }
            }
            $players = iterator_to_array($content->querySelectorAll('.player'));
            self::assertCount(count($game->players), $players);
            $names = implode("\n", PageText::lines($content));
            foreach ($game->players as $player) {
                self::assertStringContainsString($player->name, $names);
            }
            // No result data, rank, winner's icon, result colour or bar height.
            self::assertNull($content->querySelector('.players [data-score], .players [data-position], .players [data-value], .teams [data-score]'));
            self::assertNull($content->querySelector('.rank > *, .crown svg, .team-header > div:not(.mines) > svg, .player > svg, .lives svg, .ammo svg, .info svg'));
            self::assertNull($content->querySelector('.players .dead, .players .text-gold, .players .text-danger'));
            foreach ($content->querySelectorAll('.score, .lives, .ammo, .hits, .deaths, .mines') as $number) {
                self::assertDoesNotMatchRegularExpression('/[1-9]/', $number->textContent ?? '');
            }
            foreach ($content->querySelectorAll('.team') as $team) {
                self::assertStringNotContainsString('height', (string) $team->getAttribute('style'));
            }
            // The rows differ by who plays only.
            $rows = [];
            foreach ($players as $index => $player) {
                self::assertSame(($index + 1) . '.', trim($player->querySelector('.position')?->textContent ?? ($index + 1) . '.'));
                foreach (iterator_to_array($player->querySelectorAll('.name, .position, .player-avatar, .title')) as $own) {
                    $own->remove();
                }
                $rows[preg_replace(['/ style="[^"]*"/', '/text-team-\w+-\d/', '/\s+/'], ['', '', ''], $player->innerHTML)] = true;
            }
            self::assertCount(1, $rows, 'a row differs from the others: ' . implode("\n", array_keys($rows)));
        } finally {
            $this->configure(new ResultsSettings());
        }
    }

    #[Test]
    public function announcing_shows_the_last_game_and_switches_off(): void {
        $this->hiding()->hide(HidingMode::OPEN);

        $response = InProcessClient::send('POST', '/api/results-hiding/announce', '{}');

        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertFalse(json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR)['hidden']);
        $shown = Info::get('gate-game', useCache: false);
        self::assertInstanceOf(Game::class, $shown);
        self::assertSame($this->world()->code('tma'), $shown->code);
        self::assertStringNotContainsString('results.hidden', $this->screen()->headers['X-Screen']);
    }

    #[Test]
    public function a_load_with_no_game_played_from_the_one_before_is_the_same_game(): void {
        $hiding = $this->hiding();
        $hiding->hide(HidingMode::GAMES, 2);
        $now = time();

        $hiding->gameLoaded(SystemType::EVO5, ['loadTime' => $now, 'group' => '1']);
        $hiding->gameLoaded(SystemType::EVO5, ['loadTime' => $now + 1, 'group' => '1']);
        self::assertSame(1, $hiding->status()->remaining);

        // The game of that load starts: the next load is another game.
        $game = $this->world()->game('tma');
        $game->players->getAll();
        $game->teams->getAll();
        $game->setMetaValue('loadTime', $now + 1);
        $game->start = new DateTimeImmutable();
        $game->end = null;
        Info::set('evo5-game-started', $game);
        $hiding->gameLoaded(SystemType::EVO5, ['loadTime' => $now + 2, 'group' => '1']);

        $status = $hiding->status();
        self::assertSame(0, $status->remaining);
        self::assertTrue($status->hidden);
    }

    #[Test]
    public function setting_the_switch_again_keeps_what_was_hidden(): void {
        $hiding = $this->hiding();
        $game = $this->world()->game('tma');
        $hiding->hide(HidingMode::OPEN);
        self::assertTrue($hiding->hides($game));

        $hiding->hide(HidingMode::GAMES, 1);

        self::assertTrue($hiding->hides($game));
    }

    #[Test]
    public function the_game_on_the_console_is_not_counted_when_loaded_again_after_the_switch_was_set(): void {
        $game = clone $this->world()->game('tma');
        $game->players->getAll();
        $game->teams->getAll();
        $game->id = null;
        $game->start = null;
        $game->end = null;
        $game->setMetaValue('loadTime', time() - 100);
        Info::set('evo5-game-loaded', $game);
        try {
            $this->hiding()->hide(HidingMode::GAMES, 1);
            $this->hiding()->gameLoaded(SystemType::EVO5, ['loadTime' => time() + 1]);

            self::assertSame(1, $this->hiding()->status()->remaining);
        } finally {
            Info::set('evo5-game-loaded', null);
        }
    }

    #[Test]
    public function a_console_left_with_a_game_of_an_earlier_day_counts_its_next_load(): void {
        $game = clone $this->world()->game('tma');
        $game->players->getAll();
        $game->teams->getAll();
        $game->id = null;
        $game->start = null;
        $game->end = null;
        $game->setMetaValue('loadTime', time() - (2 * 86_400));
        Info::set('evo6-game-loaded', $game);
        try {
            $this->hiding()->hide(HidingMode::GAMES, 2);
            $this->hiding()->gameLoaded(SystemType::EVO6, ['loadTime' => time() + 1]);

            self::assertSame(1, $this->hiding()->status()->remaining);
        } finally {
            Info::set('evo6-game-loaded', null);
        }
    }

    #[Test]
    public function the_strip_stays_while_a_gate_with_a_longer_results_time_still_hides(): void {
        $game = clone $this->world()->game('tma');
        $game->players->getAll();
        $game->teams->getAll();
        $game->id = null;
        $game->start = new DateTimeImmutable('-900 seconds');
        $game->end = new DateTimeImmutable('-300 seconds');
        $game->setMetaValue('loadTime', time() - 900);
        Info::set('evo5-game-started', $game);
        Info::set(ResultsHiding::INFO_KEY, ['mode' => 'minutes', 'since' => time() - 3600, 'until' => time() - 10, 'minutes' => 60]);
        $this->configure(new ResultsSettings(3600));
        try {
            $status = $this->hiding()->status();

            self::assertTrue($status->lingering);
        } finally {
            $this->configure(new ResultsSettings());
            Info::set('evo5-game-started', null);
        }
    }

    #[Test]
    public function announcing_uncovers_a_game_loaded_to_be_hidden(): void {
        $game = $this->world()->game('tma');
        $game->players->getAll();
        $game->teams->getAll();
        $game->setMetaValue('resultsHidden', true);
        $game->save();
        try {
            $this->configure(new ResultsSettings());
            self::assertTrue($this->hiding()->announce());
            ModelRepository::clearInstances();

            self::assertStringNotContainsString('results.hidden', $this->screen()->headers['X-Screen']);
        } finally {
            $game->setMetaValue('resultsHidden', false);
            $game->save();
            Info::set('gate-game', null);
        }
    }

    #[Test]
    public function the_settings_of_a_new_screen_start_at_the_defaults(): void {
        App::getServiceByType(ResultsScreen::class)
            ->setSettings(new ResultsSettings(hiddenStyle: HiddenResultsStyle::CLASSIFIED));

        $response = InProcessClient::send(
            'GET',
            '/settings/gate/settings/' . ResultsScreen::getDiKey() . '?gateKey=1&screenKey=1',
        );

        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertMatchesRegularExpression('/value="reveal"[^>]*checked/s', (string) $response->getBody());
    }

    #[Test]
    public function a_change_of_group_ends_nothing(): void {
        $now = time();
        foreach ([[HidingMode::OPEN, 0], [HidingMode::MINUTES, 30], [HidingMode::GAMES, 5]] as [$mode, $value]) {
            $this->hiding()->hide($mode, $value);
            $this->hiding()->gameLoaded(SystemType::EVO5, ['loadTime' => $now, 'group' => '7']);
            $this->hiding()->gameLoaded(SystemType::EVO5, ['loadTime' => $now + 1, 'group' => '8']);
            $this->hiding()->gameLoaded(SystemType::EVO5, ['loadTime' => $now + 2]);

            $status = $this->hiding()->status();
            self::assertTrue($status->hidden, $mode->value);
            self::assertFalse($status->lingering, $mode->value);
        }
    }

    #[Test]
    public function a_request_out_of_range_changes_nothing(): void {
        foreach (['{"mode":"forever"}', '{"mode":"games","value":0}', '{"mode":"minutes","value":100000}'] as $body) {
            self::assertSame(400, InProcessClient::send('POST', '/api/results-hiding', $body)->getStatusCode(), $body);
        }
        $response = InProcessClient::send('GET', '/api/results-hiding');
        $status = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);

        self::assertFalse($status['hidden']);
        // The page counts the wait for the end by this, not by the computer's clock
        self::assertEqualsWithDelta(time(), $status['now'], 5);
    }

    private function hiding(): ResultsHiding {
        $hiding = App::getService('gate.hiding');
        assert($hiding instanceof ResultsHiding);
        return $hiding;
    }

    private function showManually(): void {
        Info::set('gate-game', $this->world()->game('tma'));
        Info::set('gate-time', time());
        ModelRepository::clearInstances();
    }

    private function screen(): PageProbe {
        $page = PageProbe::get('/gate/' . GateTypes::slug('results'), ajax: true);
        self::assertSame(200, $page->status, $page->body);
        return $page;
    }

    private function configure(ResultsSettings $settings): void {
        $gate = GateType::getBySlug(GateTypes::slug('results'));
        self::assertNotNull($gate);
        DB::update(
            GateScreenModel::TABLE,
            ['settings_serialized%bin' => igbinary_serialize($settings)],
            ['id_gate = %i', $gate->id],
        );
        $gate::clearModelCache();
        GateScreenModel::clearModelCache();
    }
}
