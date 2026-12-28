<?php

declare(strict_types=1);

namespace App\Cli\Commands\Games;

use App\Arena\Tables\Services\TableGameLinks;
use App\Competition\Models\Game as TournamentGame;
use App\Core\App;
use App\Cron\ResultsImportJob;
use App\Game\Application\Cutover\CutoverBaseline;
use App\Game\Application\Cutover\CutoverMapping;
use App\Game\Application\Cutover\CutoverPreflight;
use App\Game\Application\Cutover\CutoverReport;
use App\Game\Application\Cutover\CutoverState;
use App\Game\Application\Cutover\ResultFiles;
use App\Game\Application\GameMigration;
use App\Game\Application\GameMigrationOptions;
use App\Game\Infrastructure\LegacyGamesWithoutSecondCopies;
use App\Game\Infrastructure\MigrationLock;
use App\Game\Infrastructure\MigrationStopped;
use App\Game\Infrastructure\ReadOnlyRun;
use App\Groups\Application\GroupTakeover;
use App\Groups\Application\SessionGroupsSwitch;
use App\Install\DbInstall;
use App\Install\Install;
use App\Services\GameSaver;
use Closure;
use Dibi\Exception;
use InvalidArgumentException;
use Lsr\Db\Connection;
use Lsr\LgDomain\Db\QueryRows;
use Lsr\LgDomain\Game\System;
use Lsr\LgDomain\Migration\DeathOwnTable;
use Lsr\LgDomain\Migration\Legacy\LegacyRow;
use Lsr\LgDomain\Migration\Verify\LegacyKey;
use Lsr\LgDomain\Migration\Verify\VerificationReport;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\SignalableCommandInterface;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Lock\Exception\LockConflictedException;
use Symfony\Component\Lock\LockFactory;
use Throwable;

/**
 * Moves an arena's copy of the old database to the unified game tables, and verifies it: check, install the schema,
 * migrate, verify, record. Only a verified database may run with `LAC_UNIFIED_GAMES` on ({@see CutoverState}).
 *
 * Run by hand only, before the new application starts on the copy. Stopped, it continues where it ended.
 */
class CutoverCommand extends Command implements SignalableCommandInterface
{
    /** Exit codes: done and verified; moved but not verified; nothing verified, safe to run again */
    private const int NOT_VERIFIED = 1;
    private const int ABORTED = 2;
    private const array LANGUAGES = ['cs' => 'cs_CZ', 'en' => 'en_US'];
    /** The table of the `deathOwn` found in the result files, kept beside the report */
    private const string DEATH_OWN = ROOT . 'private/cutover-death-own.json';
    private const int HEARTBEAT_SECONDS = 10;
    /** The installer reports no progress: the move's lock is held this long while it runs */
    private const int INSTALL_SECONDS = 3600;
    private const int SHOWN = 20;
    /** The second copies of an arena's games are read at once: about 320 MB for the biggest arena. The images set 512 MB. */
    private const string MEMORY = '512M';

    private bool $stopRequested = false;
    private CutoverReport $report;
    private int $shown = 0;
    private string $lang = 'cs_CZ';
    private OutputInterface $output;

    public function __construct(
        private readonly CutoverPreflight $preflight,
        private readonly CutoverState     $state,
        private readonly CutoverBaseline  $baseline,
        private readonly ResultFiles      $resultFiles,
        private readonly GameMigration    $migration,
        private readonly MigrationLock    $lock,
        private readonly ReadOnlyRun      $readOnly,
        private readonly LockFactory      $locks,
        private readonly Connection       $db,
        private readonly GroupTakeover    $takeover,
        private readonly SessionGroupsSwitch $groups,
    ) {
        parent::__construct();
    }

    public static function getDefaultName(): ?string {
        return 'games:cutover';
    }

    public static function getDefaultDescription(): ?string {
        return 'Move a copy of the old database of an arena to the unified game tables, verify it and record it.';
    }

    protected function configure(): void {
        $this->addOption('check', null, InputOption::VALUE_NONE, 'Only check what has to hold before the games are moved; stores nothing in the database.');
        $this->addOption('mode-mapping', null, InputOption::VALUE_REQUIRED, 'The mapping of the legacy modes (JSON). Default: LAC_MODE_MAPPING, else private/mode-mapping.json, else a proposal written there.');
        $this->addOption('death-own', null, InputOption::VALUE_REQUIRED, 'Table of the deathOwn values the old rows lost (JSON). Default: read from the result files.');
        $this->addOption('accept-unmapped', null, InputOption::VALUE_NONE, 'Go on although more than 5 % of the games get no mode.');
        $this->addOption('accept-left-out', null, InputOption::VALUE_NONE, 'Count the move as verified although some games cannot be moved (the report lists them).');
        $this->addOption('without-result-files', null, InputOption::VALUE_NONE, 'Go on without the result files of the console.');
        $this->addOption('take-over', null, InputOption::VALUE_NONE, 'Run although another run holds the lock, for example one that was killed.');
        $this->addOption('lang', null, InputOption::VALUE_REQUIRED, 'Language of the report: cs or en.', 'cs');
        $this->setHelp(
            <<<'HELP'
            Run it on a copy of the old database, loaded into an empty database of the new stack, before the new
            application starts; the steps of the move are in docker/README.md. It refuses a database that already holds
            games the old one does not have.

            Exit code: <info>0</info> moved and verified (or already was): turn <info>LAC_UNIFIED_GAMES</info> on.
            <info>1</info> moved, but not verified: do not turn it on. <info>2</info> not moved (a failed check, stopped,
            or an error); run again once fixed, it continues where it ended.
            HELP,
        );
    }

    /** @return list<int> */
    public function getSubscribedSignals(): array {
        return defined('SIGINT') ? [SIGINT, SIGTERM, SIGHUP] : [];
    }

    /** The first signal stops before the next game, a second one at once. */
    public function handleSignal(int $signal, int | false $previousExitCode = 0): int | false {
        if ($this->stopRequested) {
            $this->lock->release();
            return 128 + $signal;
        }
        $this->stopRequested = true;

        return false;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        $lang = self::LANGUAGES[(string) $input->getOption('lang')] ?? null;
        if ($lang === null) {
            $output->writeln('<error>--lang is cs or en.</error>');
            return self::ABORTED;
        }
        $limit = ini_parse_quantity((string) ini_get('memory_limit'));
        if ($limit >= 0 && $limit < ini_parse_quantity(self::MEMORY)) {
            ini_set('memory_limit', self::MEMORY);
        }
        $this->lang = $lang;
        $this->output = $output;
        $this->report = new CutoverReport();
        $this->shown = 0;
        $check = (bool) $input->getOption('check');

        // Never held longer than its short lifetime: a killed run must not stop the imports for an hour
        $scan = $this->locks->createLock(ResultsImportJob::LOCK, MigrationLock::TTL);
        $scanRuns = static fn (): string => lang(
            'Aplikace právě prochází výsledkové soubory. Zastavte ji (kromě databáze a Redisu) a zkuste to znovu.',
            context: 'cutover',
        );
        // Acquiring a lock already held renews it, also one that ran out while the installer worked. Where a scan of the
        // application has taken it meanwhile, the move may not go on beside it
        $refreshScan = static function () use ($scan): void {
            if ( ! $scan->acquire()) {
                throw new LockConflictedException('The lock of the results scan is taken.');
            }
        };
        // The groups a run that was stopped, or one before the variable was set, did not take over
        $takeover = $this->groups->wanted && ! $check;
        $stop = function (): void {
            if ($this->stopRequested) {
                throw new MigrationStopped('Stopped by a signal.');
            }
        };
        try {
            if ($this->alreadyVerified($takeover)) {
                if ($takeover) {
                    $this->takeOverGroups($stop);
                }
                return self::SUCCESS;
            }

            $mapping = $this->preflight->run(
                $this->report,
                $this->option($input, 'mode-mapping'),
                (bool) $input->getOption('accept-unmapped'),
                (bool) $input->getOption('without-result-files'),
            );
            $deathOwnFile = $this->option($input, 'death-own');
            if ($deathOwnFile !== null && ! is_file($deathOwnFile)) {
                $this->report->fail(static fn (): string => sprintf(lang('Soubor %s neexistuje.', context: 'cutover'), $deathOwnFile));
            }
            $this->flush();
            if ($mapping === null || $this->report->failed()) {
                return $this->refuse();
            }
            if ($check) {
                $this->report->section(static fn (): string => lang('Vše připraveno, nic jsem neměnil.', context: 'cutover'));
                $this->flush();
                return self::SUCCESS;
            }

            if ( ! $this->lock->acquire((bool) $input->getOption('take-over'))) {
                $holder = (string) $this->lock->holder();
                $this->report->fail(
                    static fn (): string => sprintf(
                        lang('Jiný převod právě běží (%s). Pokud ne, spusťte znovu s --take-over.', context: 'cutover'),
                        $holder,
                    ),
                );
                return $this->refuse();
            }
            if ( ! $scan->acquire()) {
                $this->report->fail($scanRuns);
                return $this->refuse();
            }

            // Another run may have finished between the first look and the locks
            if ($this->alreadyVerified($takeover)) {
                if ($takeover) {
                    $this->takeOverGroups($stop);
                }
                return self::SUCCESS;
            }
            if ($this->state->record() !== null) {
                $this->state->moving();
            }

            return $this->cutover($input, $mapping, $deathOwnFile, $refreshScan);
        } catch (LockConflictedException) {
            $this->report->fail($scanRuns);
            return $this->refuse();
        } catch (MigrationStopped) {
            $this->report->fail(
                static fn (): string => lang('Zastaveno. Spusťte znovu, převod bude pokračovat.', context: 'cutover'),
            );
            return $this->refuse();
        } catch (Throwable $e) {
            $message = $e->getMessage();
            $this->report->fail(static fn (): string => sprintf(lang('Chyba: %s', context: 'cutover'), $message));
            if ($output->isVerbose()) {
                $output->writeln(OutputFormatter::escape((string) $e));
            }
            return $this->refuse();
        } finally {
            $this->stopRequested = false;
            $scan->release();
            $this->lock->release();
        }
    }

    private function alreadyVerified(bool $takeover): bool {
        $record = $this->state->record();
        if ($record === null || ! $this->state->matches($record)) {
            return false;
        }
        $at = $record['verifiedAt']->format('j. n. Y H:i');
        $this->report->ok(
            static fn (): string => sprintf(
                $takeover
                    ? lang('Tato databáze už byla převedena a zkontrolována %s. Hry neměním.', context: 'cutover')
                    : lang('Tato databáze už byla převedena a zkontrolována %s. Nic neměním.', context: 'cutover'),
                $at,
            ),
        );
        $this->flush();

        return true;
    }

    /**
     * @param Closure(): void $refreshScan Throws when the lock of the results scan is lost
     *
     * @throws Throwable
     */
    private function cutover(InputInterface $input, CutoverMapping $mapping, ?string $deathOwnFile, Closure $refreshScan): int {
        $started = hrtime(true);
        $beat = hrtime(true);
        $heartbeat = function () use (&$beat, $refreshScan): void {
            if ($this->stopRequested) {
                throw new MigrationStopped('Stopped by a signal.');
            }
            if (hrtime(true) - $beat >= self::HEARTBEAT_SECONDS * 1_000_000_000) {
                $beat = hrtime(true);
                $this->lock->renew();
                $refreshScan();
                $this->output->write('.');
            }
        };

        $this->section(static fn (): string => lang('Úprava databáze', context: 'cutover'));
        $this->lock->renew(self::INSTALL_SECONDS);
        $log = new BufferedOutput();
        if ( ! Install::install(false, $log)) {
            $this->output->writeln(OutputFormatter::escape($log->fetch()));
            $this->report->fail(static fn (): string => lang('Instalace databáze selhala.', context: 'cutover'));
            return $this->refuse();
        }
        // A database recorded as upgraded without a column would fail every import, and never be repaired
        $missing = DbInstall::missingColumns();
        if ($missing !== []) {
            $this->report->fail(
                static fn (): string => sprintf(
                    lang('V databázi chybí sloupce, které nová verze potřebuje: %s. Instalace je nepřidala a opakované spuštění je nepřidá; proč, stojí v logs/db-*.log. Vraťte se zatím ke staré verzi (v její databázi se nic nezměnilo) a pošlete tento výpis s logem vývojářům.', context: 'cutover'),
                    implode(', ', $missing),
                ),
            );
            return $this->refuse();
        }
        // The installer skips this step with the switch on; links of games stored before the move
        (new TableGameLinks())->reconcile();
        // Back to the short lifetime, renewed by the heartbeat
        $this->lock->renew();
        $refreshScan();
        $this->report->ok(static fn (): string => lang('Schéma databáze je aktuální, stoly u her propojené.', context: 'cutover'));
        $mapping->store();

        $deathOwn = $this->deathOwn($deathOwnFile, $heartbeat);
        $fingerprint = $this->state->fingerprint();
        $content = $this->state->content();
        $options = new GameMigrationOptions($mapping->mapping, $deathOwn, true, heartbeat: $heartbeat);

        $this->section(static fn (): string => lang('Převod her', context: 'cutover'));
        $sources = [];
        $leftOut = [];
        foreach ([System::Evo5, System::Evo6] as $system) {
            $source = $sources[$system->value] = $this->migration->source($system);
            $matches = $this->baseline->unchangedMatches($this->matchesOfSecondCopies($source));
            $leftOut[$system->value] = $this->migrate($source, $options);
            // At once: a run that does not pass would not find them again, the move has repointed them
            $this->baseline->adoptMatches($matches);
        }

        $this->section(static fn (): string => lang('Kontrola převedených her', context: 'cutover'));
        $clean = true;
        $accepted = (bool) $input->getOption('accept-left-out');
        $verifyOptions = new GameMigrationOptions($mapping->mapping, $deathOwn, heartbeat: $heartbeat);
        $summary = ['systems' => []];
        foreach ($sources as $system => $source) {
            // Games the new tables cannot hold are not stored, so the verification misses them
            $unstorable = $leftOut[$system]['unstorable'];
            [$report, $differences] = $this->verify($source, $verifyOptions, $unstorable);
            if ($differences !== []) {
                // Moved before with other inputs: a run that stopped or did not pass, with another mode mapping or
                // deathOwn table, or a game the old version changed since
                $this->migration->refresh($source, $options, $differences);
                $this->output->writeln('');
                $again = count($differences);
                $this->report->info(
                    static fn (): string => sprintf(
                        lang('%s: %d her se lišilo od staré databáze, převedl jsem je znovu.', context: 'cutover'),
                        strtoupper($system),
                        $again,
                    ),
                );
                [$report, $differences] = $this->verify($source, $verifyOptions, $unstorable);
            }
            $summary['systems'][$system] = $this->counts(System::from($system), $source, count($leftOut[$system]['games']));
            $checked = $report->checked;
            $gone = array_map(static fn (LegacyKey $key): int => $key->legacyId, $report->gone);
            if ($differences !== []) {
                $clean = false;
                $this->report->fail(
                    static fn (): string => sprintf(
                        lang('%s: %d her se liší od staré databáze. Čísla her:', context: 'cutover'),
                        strtoupper($system),
                        count($differences),
                    ),
                );
                $this->report->items(array_map(strval(...), $differences), self::SHOWN);
            }
            if ($gone !== []) {
                $clean = false;
                $this->report->fail(
                    static fn (): string => sprintf(
                        lang('%s: %d her bylo po převodu ve staré databázi smazáno. Vyprázdněte databázi nové verze a nahrajte kopii znovu.', context: 'cutover'),
                        strtoupper($system),
                        count($gone),
                    ),
                );
                $this->report->items(array_map(strval(...), $gone), self::SHOWN);
            }
            if ($differences === [] && $gone === [] && $checked > 0) {
                $this->report->ok(
                    static fn (): string => sprintf(
                        lang('%s: zkontrolováno %d her, všechny převedené odpovídají staré databázi.', context: 'cutover'),
                        strtoupper($system),
                        $checked,
                    ),
                );
            }
            $this->flush();
        }

        $lost = array_merge(...array_values(array_map(static fn (array $result): array => $result['games'], $leftOut)));
        if ($lost !== []) {
            $text = static fn (): string => sprintf(lang('Nepřevedené hry (%d), v nové verzi nebudou:', context: 'cutover'), count($lost));
            $accepted ? $this->report->warn($text) : $this->report->fail($text);
            $this->report->items($lost, self::SHOWN);
            $clean = $clean && $accepted;
        }
        $withoutGame = $this->migration->matchesWithoutGame();
        if ($withoutGame !== []) {
            $this->report->info(
                static fn (): string => sprintf(
                    lang('Zápasy turnajů, jejichž hra v databázi chybí (i dříve): %d', context: 'cutover'),
                    count($withoutGame),
                ),
            );
        }
        if ($this->state->content() !== $content) {
            $clean = false;
            $this->report->fail(
                static fn (): string => lang(
                    'Během převodu někdo zapsal do starých tabulek. Zastavte aplikaci a spusťte převod znovu.',
                    context: 'cutover',
                ),
            );
        }

        $seconds = (int) ((hrtime(true) - $started) / 1_000_000_000);
        if ( ! $clean) {
            $this->section(static fn (): string => lang('Převod NEPROŠEL kontrolou. Přepínač nezapínejte.', context: 'cutover'));
            if ($lost !== [] && ! $accepted) {
                $this->report->info(
                    static fn (): string => lang(
                        'Pokud nepřevedené hry nevadí, spusťte znovu s --accept-left-out.',
                        context: 'cutover',
                    ),
                );
            }
            $this->report->info(
                static fn (): string => lang(
                    'Stará databáze se nezměnila: spusťte starou verzi a pošlete tento výpis vývojáři.',
                    context: 'cutover',
                ),
            );
            $this->finish();
            return self::NOT_VERIFIED;
        }

        $summary += ['mapping' => $mapping->file, 'leftOut' => count($lost), 'seconds' => $seconds];
        // The record and what the way back compares with are written together or not at all
        GameSaver::whole(function () use ($summary, $fingerprint): void {
            $this->baseline->capture();
            $this->state->markVerified($summary, $fingerprint);
        });
        // Only now: what writes a game asks for the recorded move
        if ($this->groups->wanted) {
            $this->takeOverGroups($heartbeat);
        }
        $this->section(
            static fn (): string => sprintf(
                lang('Převod je hotový a zkontrolovaný (%s).', context: 'cutover'),
                sprintf('%d min %d s', intdiv($seconds, 60), $seconds % 60),
            ),
        );
        $this->report->info(static fn (): string => lang('Teď v .env nastavte LAC_UNIFIED_GAMES=true', context: 'cutover'));
        if ($mapping->file !== CutoverPreflight::MAPPING) {
            $this->report->info(static fn (): string => sprintf(lang('a LAC_MODE_MAPPING=%s', context: 'cutover'), $mapping->file));
        }
        $this->report->info(
            static fn (): string => lang(
                'a spusťte novou verzi. Zkontrolujte seznam her, zahrajte zkušební hru a vytiskněte ji.',
                context: 'cutover',
            ),
        );
        $this->finish();

        return self::SUCCESS;
    }

    /**
     * The old groups with games become session groups, as `groups:migrate` makes them. A group that fails stays an old
     * one and does not fail the move: that command takes it over later.
     *
     * @param Closure(): void $heartbeat
     */
    private function takeOverGroups(Closure $heartbeat): void {
        $this->section(static fn (): string => lang('Převzetí skupin', context: 'cutover'));
        [$taken, $failed] = $this->takeover->all(function (int $id, string $name, ?Throwable $e) use ($heartbeat): void {
            $heartbeat();
            if ($e !== null) {
                $this->report->warn(
                    static fn (): string => sprintf(
                        lang('Skupina %d (%s) se nepřevzala: %s', context: 'cutover'),
                        $id,
                        $name,
                        $e->getMessage(),
                    ),
                );
            }
        });
        $count = count($taken);
        $this->report->info(static fn (): string => sprintf(lang('Převzaté skupiny: %d', context: 'cutover'), $count));
        if ($failed > 0) {
            $this->report->warn(
                static fn (): string => lang(
                    'Nepřevzaté skupiny převezme po zapnutí příkaz groups:migrate.',
                    context: 'cutover',
                ),
            );
        }
        foreach ($this->takeover->unlinked() as [$name, $games]) {
            $this->report->warn(
                static fn (): string => sprintf(
                    lang('Skupina %s: her bez hráčů ze skupiny je %d, jejich hráče a platby doplňte ve skupině.', context: 'cutover'),
                    $name,
                    $games,
                ),
            );
        }
        $this->flush();
    }

    /**
     * @return array{games: list<string>, unstorable: list<int>} The games left out, described, and the ids of the ones
     *                                                          the new tables cannot hold
     * @throws Throwable
     */
    private function migrate(LegacyGamesWithoutSecondCopies $source, GameMigrationOptions $options): array {
        $system = $source->system;
        $changed = $this->migration->refresh($source, $options, $this->migration->changedGames($source));
        $result = $this->migration->backfill($source, $options);
        $this->output->writeln('');

        $reasons = [];
        foreach ([$changed, $result] as $run) {
            foreach ($run->report->anomalies as $anomaly) {
                $reasons[$anomaly->legacyId] = $anomaly->kind->value;
            }
        }
        $unstorable = [];
        foreach ([...$changed->unstorable, ...$result->unstorable] as $message) {
            if (preg_match('/ game (\d+) cannot be stored: (.*)$/', $message, $match) === 1) {
                $unstorable[] = (int) $match[1];
                $reasons[(int) $match[1]] = $match[2];
            }
        }

        $games = [];
        if ($reasons !== []) {
            foreach (
                QueryRows::fetch(
                    $this->db,
                    'SELECT [id_game], [code], [start] FROM %n WHERE [id_game] IN %in ORDER BY [start]',
                    $system->value . '_games',
                    array_keys($reasons),
                ) as $row
            ) {
                $games[] = strtoupper($system->value) . ' ' . $row->string('start') . ' ' . $row->string('code')
                    . ' (' . $reasons[$row->int('id_game')] . ')';
            }
        }

        return ['games' => $games, 'unstorable' => $unstorable];
    }

    /**
     * @param list<int> $unstorable
     *
     * @return array{VerificationReport, list<int>} The report and the legacy ids of the games that differ
     * @throws Throwable
     */
    private function verify(LegacyGamesWithoutSecondCopies $source, GameMigrationOptions $options, array $unstorable): array {
        [$report, $snapshots, $numbers] = ($this->readOnly)(
            fn (Connection $db): array => $this->migration->on($db)->verify($source, $options),
        );
        $differences = [
            ...array_column($report->mismatches, 'legacyId'),
            ...array_diff(array_map(static fn (LegacyKey $key): int => $key->legacyId, $report->missing), $unstorable),
            // `evo5 12`
            ...array_map(static fn (string $game): int => (int) substr($game, (int) strrpos($game, ' ') + 1), [...$snapshots, ...$numbers]),
        ];
        $differences = array_values(array_unique($differences));
        sort($differences);

        return [$report, $differences];
    }

    /**
     * Tournament matches that point to a second copy the move leaves out: it points them to the kept game.
     *
     * @return list<int>
     * @throws Exception
     */
    private function matchesOfSecondCopies(LegacyGamesWithoutSecondCopies $source): array {
        if ($source->tournamentCodes === []) {
            return [];
        }

        return array_map(
            static fn (LegacyRow $row): int => $row->int('id_game'),
            QueryRows::fetch(
                $this->db,
                'SELECT [id_game] FROM %n WHERE [code] IN %in',
                TournamentGame::TABLE,
                array_map(strval(...), array_keys($source->tournamentCodes)),
            ),
        );
    }

    /**
     * @return array{legacy: int, moved: int, secondCopies: int, deathOwnUnknown: int}
     * @throws Throwable
     */
    private function counts(System $system, LegacyGamesWithoutSecondCopies $source, int $leftOut): array {
        $count = fn (string $sql, mixed ...$args): int => QueryRows::fetch($this->db, $sql, ...$args)[0]->int('n');
        $counts = [
            'legacy'          => $count('SELECT COUNT(*) AS [n] FROM %n', $system->value . '_games'),
            'moved'           => $count("SELECT COUNT(*) AS [n] FROM [game_legacy_ids] WHERE [entity] = 'game' AND [system] = %s", $system->value),
            'secondCopies'    => count($source->secondCopies),
            'deathOwnUnknown' => $count(
                'SELECT COUNT(*) AS [n] FROM %n WHERE [scoring_death_own] IS NULL AND [scoring_hit_own] IS NOT NULL',
                'game_settings_' . $system->value,
            ),
        ];
        $held = count($source->held);
        if ($held > 0) {
            $this->report->info(
                static fn (): string => sprintf(
                    lang('%s: her hraných v nové verzi, které zůstávají, jak je má: %d.', context: 'cutover'),
                    strtoupper($system->value),
                    $held,
                ),
            );
        }
        if ($counts['legacy'] > 0) {
            $this->report->info(
                static fn (): string => sprintf(
                    lang('%s: %d her ve staré databázi, převedeno %d, druhých kopií vynecháno %d, nepřevedeno %d.', context: 'cutover'),
                    strtoupper($system->value),
                    $counts['legacy'],
                    $counts['moved'],
                    $counts['secondCopies'],
                    $leftOut,
                ),
            );
            $this->report->info(
                static fn (): string => sprintf(
                    lang('%s: u %d her neznáme body za zásah od spoluhráče; přepočet skóre je u nich nezmění.', context: 'cutover'),
                    strtoupper($system->value),
                    $counts['deathOwnUnknown'],
                ),
            );
        }

        return $counts;
    }

    /**
     * @param Closure(): void $heartbeat
     *
     * @throws Throwable
     */
    private function deathOwn(?string $file, Closure $heartbeat): DeathOwnTable {
        if ($file === null) {
            $found = $this->resultFiles->deathOwn($heartbeat);
            $file = self::DEATH_OWN;
            if (file_put_contents($file, json_encode($found['table'], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)) === false) {
                throw new InvalidArgumentException('Cannot write ' . $file);
            }
            $this->report->ok(
                static fn (): string => sprintf(
                    lang('Body za zásah od spoluhráče z %d výsledkových souborů: %d dní a módů.', context: 'cutover'),
                    $found['files'],
                    count($found['table']),
                ),
            );
        }

        return DeathOwnTable::fromArray(json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR));
    }

    private function option(InputInterface $input, string $name): ?string {
        $value = $input->getOption($name);

        return is_string($value) && $value !== '' ? $value : null;
    }

    /** @param Closure(): string $text */
    private function section(Closure $text): void {
        $this->report->section($text);
        $this->flush();
    }

    private function flush(): void {
        $this->output->write(OutputFormatter::escape($this->report->render(App::getInstance()->translations, $this->lang, $this->shown)));
        $this->shown = $this->report->count();
    }

    private function refuse(): int {
        $this->report->info(
            static fn (): string => lang('Databáze nebyla zkontrolovaná jako převedená. Přepínač nezapínejte.', context: 'cutover'),
        );
        $this->finish();

        return self::ABORTED;
    }

    /** Shows the rest of the report and keeps the whole of it, in both languages, with the logs. */
    private function finish(): void {
        $this->flush();
        $folder = LOG_DIR . 'cutover/';
        if ( ! is_dir($folder) && ! mkdir($folder, 0o775, true) && ! is_dir($folder)) {
            return;
        }
        $name = $folder . date('Y-m-d-His') . '-cutover-';
        $translations = App::getInstance()->translations;
        foreach (self::LANGUAGES as $short => $lang) {
            file_put_contents($name . $short . '.txt', $this->report->render($translations, $lang, whole: true));
        }
        $translations->setLang($this->lang);
        $this->output->writeln("\n" . $name . '{cs,en}.txt');
    }
}
