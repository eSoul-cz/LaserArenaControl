<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Cli\Commands\Games\RecalculateSkillsGameCommand;
use App\Cli\Commands\Regression\CalculateHitsRegressionCommand;
use App\Cli\Commands\Regression\UpdateRegressionModelsCommand;
use App\Core\Info;
use App\Exceptions\InsufficientRegressionDataException;
use App\Game\Application\Cutover\CutoverState;
use App\Game\Application\GameMigration;
use App\Game\Application\GameMigrationOptions;
use App\Game\Application\Query\GameIndex;
use App\Game\Application\Query\RegressionData;
use App\Game\Application\SwitchedRegressionStatCalculator;
use App\Game\Application\UnifiedGamesSwitch;
use App\GameModels\Factory\GameModeFactory;
use App\GameModels\Tools\Lasermaxx\RegressionStatCalculator;
use DateTimeImmutable;
use Lsr\Core\App;
use Lsr\CQRS\CommandBus;
use Lsr\Db\DB;
use Lsr\Lg\Results\Enums\GameModeType;
use Lsr\LgDomain\Game\System;
use Lsr\LgDomain\Migration\NoLegacyModeMapping;
use Lsr\Orm\ModelRepository;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Tests\Support\Pages\UsesPageWorld;

/**
 * The regression models of hits and deaths fitted from the unified tables are those the shared calculator fits from the
 * legacy games, but for one rule of the library: a game in which players change colour has no team mates, so its
 * colours are no teams of a team model.
 *
 * Needs an installed database without games, made for tests, and Redis; run with `composer test:db`.
 */
final class RegressionModelsTest extends TestCase
{
    use UsesPageWorld;

    /**
     * The games of the world played as colour switching (Barvičky), by their title. The world's zombie games end with
     * everybody on one colour, so they give no team sample with either tables.
     */
    private const array COLOUR_GAMES = ['bases', 'csgo'];

    private static function games(): array {
        return [
            'tma'          => 'evo5-0504013-0953_archive-3-team-tma',
            'tma-2'        => 'evo5-0504006-0616_archive-3-team-tma',
            'bases'        => 'evo5-0504013-0957_archive-3-team-zakladny',
            'bases-2'      => 'evo5-0504011-0053_archive-3-team-zakladny',
            'csgo'         => 'evo5-0504011-0026_archive-3-team-csgo',
            'csgo-2'       => 'evo5-0504010-0086_archive-3-team-csgo',
            'real-life'    => 'evo5-0504011-0746_archive-3-team-real-life',
            'birthday'     => 'evo5-0504009-0063_archive-1-team-narozeniny',
            'deathmatch'   => 'evo5-0504010-0030_archive-1-team-deathmach',
            'default'      => 'evo5-0504011-0020_archive-1-team-default',
            'survival'     => 'evo5-0504013-0954_archive-3-solo-survival',
        ];
    }

    protected function setUp(): void {
        parent::setUp();
        $this->world();
        DB::getConnection()->begin();
        DB::update('evo5_games', ['mode_name' => '3-TEAM-Barvicky'], ['[code] IN %in', array_map($this->world()->code(...), self::COLOUR_GAMES)]);
        DB::delete('games', ['1 = 1']);
        $migration = App::getServiceByType(GameMigration::class);
        self::assertNotNull($migration);
        $options = new GameMigrationOptions(new NoLegacyModeMapping(), write: true, recalculate: false);
        foreach ([System::Evo5, System::Evo6] as $system) {
            $migration->backfill($migration->source($system), $options);
        }
    }

    protected function tearDown(): void {
        if (self::$world !== null) {
            DB::getConnection()->rollback();
            Info::clearStaticCache();
            ModelRepository::clearInstances();
        }
        parent::tearDown();
    }

    #[Test]
    public function the_same_samples_give_the_same_coefficients(): void {
        $withColours = $this->models(new RegressionStatCalculator());
        $unified = $this->models($this->calculator(true));
        // The approved difference, shown: the legacy view fits the colours of these games as teams
        self::assertNotEquals($withColours['hits TEAM'], $unified['hits TEAM']);
        // Solo games have no teams to leave out
        self::assertSame($withColours['hits SOLO'], $unified['hits SOLO']);

        $this->deleteColourGamesFromLegacyTables();
        $legacy = $this->models(new RegressionStatCalculator());

        self::assertIsArray($legacy['hits TEAM']);
        self::assertIsArray($legacy['deaths TEAM']);
        $this->assertSameModels($legacy, $unified);
    }

    #[Test]
    public function the_commands_store_and_predict_the_same_models_from_either_tables(): void {
        $this->deleteColourGamesFromLegacyTables();
        [$legacyStored, $legacyPrediction] = $this->runCommands($this->calculator(false));
        [$stored, $prediction] = $this->runCommands($this->calculator(true));

        self::assertArrayHasKey('hitModelTEAM', $legacyStored);
        self::assertSame(array_keys($legacyStored), array_keys($stored));
        $this->assertSameModels($legacyStored, $stored);
        self::assertStringContainsString('Prediction: ', $legacyPrediction);
        self::assertEqualsWithDelta($this->predicted($legacyPrediction), $this->predicted($prediction), 1e-6);
    }

    #[Test]
    public function the_command_recalculates_the_skills_of_stored_games_with_the_switch_on(): void {
        $games = App::getServiceByType(GameIndex::class);
        $commands = App::getServiceByType(CommandBus::class);
        self::assertNotNull($games);
        self::assertNotNull($commands);
        DB::update('game_players', ['skill' => 1], ['1 = 1']);
        DB::update('games', ['synced_at' => new DateTimeImmutable()], ['1 = 1']);

        // Changes by hand need a database whose move was verified
        $state = new CutoverState(DB::getConnection());
        $state->markVerified([], $state->fingerprint());
        $command = new CommandTester(new RecalculateSkillsGameCommand(new UnifiedGamesSwitch(true), $games, $commands, $state));

        try {
            self::assertSame(0, $command->execute(['limit' => 3]));
        } finally {
            DB::delete(CutoverState::TABLE, ['1 = 1']);
        }
        self::assertSame(3, substr_count($command->getDisplay(), 'Calculating game '));
        $changed = DB::select('game_players', 'COUNT(DISTINCT [game_id])')->where('[skill] <> 1')->fetchSingle(false);
        // The changed games, and they alone, are to be sent again
        $unsent = DB::select('games', 'COUNT(*)')->where('[synced_at] IS NULL')->fetchSingle(false);
        self::assertSame([3, 3], [(int) $changed, (int) $unsent]);
    }

    private function calculator(bool $unified): SwitchedRegressionStatCalculator {
        $data = App::getServiceByType(RegressionData::class);
        self::assertNotNull($data);
        return new SwitchedRegressionStatCalculator(new UnifiedGamesSwitch($unified), $data);
    }

    /** @return array<string, numeric[]|null> Every model the calculator can fit, null without enough samples */
    private function models(RegressionStatCalculator $calculator): array {
        $fits = [];
        foreach ([null, ...GameModeFactory::getAll()] as $mode) {
            $suffix = $mode === null ? '' : ' of mode ' . $mode->id;
            if ($mode !== null) {
                $mode->rankable = false;
            }
            foreach (GameModeType::cases() as $type) {
                $fits['hits ' . $type->value . $suffix] = static fn (): array => $calculator->calculateHitRegression($type, $mode);
                $fits['deaths ' . $type->value . $suffix] = static fn (): array => $calculator->calculateDeathRegression($type, $mode);
            }
            $fits['own hits' . $suffix] = static fn (): array => $calculator->calculateHitOwnRegression($mode);
            $fits['own deaths' . $suffix] = static fn (): array => $calculator->calculateDeathOwnRegression($mode);
        }

        $models = [];
        foreach ($fits as $name => $fit) {
            try {
                $models[$name] = $fit();
            } catch (InsufficientRegressionDataException) {
                $models[$name] = null;
            }
        }
        GameModeFactory::clearStaticCache();
        ModelRepository::clearInstances();
        return $models;
    }

    /** @return array{array<string, numeric[]>, string} The stored models by their keys, and what `regression:hits` says */
    private function runCommands(RegressionStatCalculator $calculator): array {
        DB::delete(Info::TABLE, ['[key] LIKE %~like~', 'Model']);
        Info::clearStaticCache();

        $update = new CommandTester(
            new UpdateRegressionModelsCommand(
                $calculator,
                // The calculator is told which tables to read; the command only asks whether they may be read
                new UnifiedGamesSwitch(false),
                App::getServiceByType(CutoverState::class) ?? self::fail('No cutover state'),
            ),
        );
        self::assertSame(0, $update->execute([]));
        $stored = [];
        $keys = DB::select(Info::TABLE, '[key]')->where('[key] LIKE %~like~', 'Model')->orderBy('[key]')->fetchPairs(cache: false);
        foreach ($keys as $key) {
            /** @var numeric[] $model */
            $model = Info::get($key, useCache: false);
            $stored[$key] = $model;
        }

        $hits = new CommandTester(new CalculateHitsRegressionCommand($calculator));
        self::assertSame(0, $hits->execute([]));
        return [$stored, $hits->getDisplay()];
    }

    private function predicted(string $output): float {
        self::assertSame(1, preg_match('/Prediction: (\S+) hits/', $output, $match), $output);
        return (float) $match[1];
    }

    /**
     * @param array<string, numeric[]|null> $expected
     * @param array<string, numeric[]|null> $actual
     */
    private function assertSameModels(array $expected, array $actual): void {
        self::assertSame(array_keys($expected), array_keys($actual));
        foreach ($expected as $name => $model) {
            if ($model === null) {
                self::assertNull($actual[$name], $name);
                continue;
            }
            self::assertNotNull($actual[$name], $name);
            self::assertCount(count($model), $actual[$name], $name);
            foreach ($model as $i => $coefficient) {
                // Rounding: the samples come in another order, and the sums of the fitting depend on it
                self::assertEqualsWithDelta(
                    $coefficient,
                    $actual[$name][$i],
                    1e-7 * max(1.0, abs((float) $coefficient)),
                    $name . ' [' . $i . ']',
                );
            }
        }
    }

    private function deleteColourGamesFromLegacyTables(): void {
        DB::delete('evo5_games', ['[code] IN %in', array_map($this->world()->code(...), self::COLOUR_GAMES)]);
        ModelRepository::clearInstances();
    }
}
