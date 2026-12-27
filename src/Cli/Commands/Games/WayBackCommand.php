<?php

declare(strict_types=1);

namespace App\Cli\Commands\Games;

use App\Core\App;
use App\Game\Application\Cutover\CutoverBaseline;
use App\Game\Application\Cutover\CutoverReport;
use App\Game\Application\Cutover\CutoverState;
use App\Game\Application\Cutover\ResultFiles;
use App\Game\Application\UnifiedGamesSwitch;
use App\Services\FeatureConfig;
use App\Services\GameSaver;
use Closure;
use DateTimeImmutable;
use Dibi\Exception;
use JsonException;
use Lsr\Db\Connection;
use Lsr\LgDomain\Db\QueryRows;
use Lsr\LgDomain\Game\System;
use Lsr\LgDomain\Migration\Legacy\LegacyRow;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Prepares going back to the old version after the cutover. It writes a SQL file for the old database with the code and
 * start of every game of the new one, as empty games the old database takes only where it lacks them, and the codes
 * LaserLiga has got, and says what staff entered since the database was copied that the old version will not have.
 *
 * The old version reads the result files again, finds each of those games by its start and fills it in under its code,
 * so printed codes keep working and LaserLiga keeps one game.
 *
 * With `--switch-off` the way back stays on this database: the same statements run here, and the old import reads the
 * result files with LaserLiga switched off, which keeps what it got from the new version.
 */
class WayBackCommand extends Command
{
    private const array LANGUAGES = ['cs' => 'cs_CZ', 'en' => 'en_US'];
    private const int SHOWN = 30;
    /** Codes in one statement of the SQL file */
    private const int CODES = 500;

    public function __construct(
        private readonly CutoverState       $state,
        private readonly CutoverBaseline    $baseline,
        private readonly ResultFiles        $resultFiles,
        private readonly UnifiedGamesSwitch $unified,
        private readonly FeatureConfig      $features,
        private readonly Connection         $db,
    ) {
        parent::__construct();
    }

    public static function getDefaultName(): ?string {
        return 'games:way-back';
    }

    public static function getDefaultDescription(): ?string {
        return 'Prepare going back to the old version: the games played since the cutover, and what staff input is lost.';
    }

    protected function configure(): void {
        $this->addOption('output', null, InputOption::VALUE_REQUIRED, 'The SQL file to write. Default: private/way-back-<time>.sql.');
        $this->addOption('switch-off', null, InputOption::VALUE_NONE, 'Go back by the switch, on this database: fill the old tables here from the result files.');
        $this->addOption('since', null, InputOption::VALUE_REQUIRED, 'When the old version was stopped, for a database the new one ran on before the move.');
        $this->addOption('while-running', null, InputOption::VALUE_NONE, 'Only look: run although the new application runs, so the list is not complete.');
        $this->addOption('lang', null, InputOption::VALUE_REQUIRED, 'Language of the report: cs or en.', 'cs');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        $lang = self::LANGUAGES[(string) $input->getOption('lang')] ?? null;
        if ($lang === null) {
            $output->writeln('<error>--lang is cs or en.</error>');
            return self::INVALID;
        }
        $report = new CutoverReport();
        try {
            $record = $this->state->record();
            if ($record === null) {
                $report->fail(
                    static fn (): string => lang('Tato databáze nebyla převedená (games:cutover), není odkud se vracet.', context: 'cutover'),
                );
                $this->show($output, $report, $lang);
                return self::FAILURE;
            }

            $switchOff = (bool) $input->getOption('switch-off');
            if ($switchOff && $this->unified->enabled) {
                $report->fail(
                    static fn (): string => lang(
                        'Nejdřív v .env smažte řádek LAC_UNIFIED_GAMES a spusťte příkaz znovu.',
                        context: 'cutover',
                    ),
                );
                $this->show($output, $report, $lang);
                return self::FAILURE;
            }
            $since = $input->getOption('since');
            $since = is_string($since) && $since !== '' ? new DateTimeImmutable($since) : null;

            $file = $input->getOption('output');
            $file = is_string($file) && $file !== '' ? $file : ROOT . 'private/way-back-' . date('Y-m-d-His') . '.sql';
            $at = $record['verifiedAt']->format('j. n. Y H:i');
            $report->section(static fn (): string => sprintf(lang('Návrat ke staré verzi (převod z %s)', context: 'cutover'), $at));
            // A look while the application runs may not change anything
            $stopped = $this->stopped($report, ! $switchOff && (bool) $input->getOption('while-running'));
            if ($stopped === null) {
                $this->show($output, $report, $lang);
                return self::FAILURE;
            }
            $this->runningGames($report);
            $games = $this->newGames($since);
            $all = $this->allGames();
            $statements = $this->statements($all, $this->sentCodes());
            $count = count($games);
            $total = count($all);
            // Not while the application runs: a file left behind would be taken for the whole list later
            if ($stopped) {
                $this->write($statements, $this->emptyReport($games), $file);
                $file = realpath($file) ?: $file;
                $report->ok(
                    static fn (): string => sprintf(
                        lang('Soubor %s obsahuje všechny hry nové databáze (%d), stará si z nich vezme jen ty, které nemá. Hry od zkopírování databáze: %d.', context: 'cutover'),
                        $file,
                        $total,
                        $count,
                    ),
                );
            } else {
                $report->info(
                    static fn (): string => sprintf(
                        lang('Jen k nahlédnutí, soubor pro starou verzi se nezapsal. Her v nové databázi: %d, od zkopírování databáze: %d.', context: 'cutover'),
                        $total,
                        $count,
                    ),
                );
            }
            if ($this->baseline->ranBefore()) {
                $report->warn(
                    static fn (): string => lang(
                        'Nová verze na této databázi běžela už před přípravou převodu: co se v ní tehdy zadalo, ve výpisu chybí, a hry z té doby se nepočítají mezi nové. S volbou --since="RRRR-MM-DD HH:MM" (kdy se zastavila stará verze) je zkontroluje i ony.',
                        context: 'cutover',
                    ),
                );
            }
            if ($switchOff) {
                $this->fillHere($report, $statements, $output);
            } else {
                $this->missingFiles($report, $games);
            }
            $this->lost($report, $games, $switchOff);
            if ($switchOff) {
                $this->startSteps($report);
            } elseif ($stopped) {
                $this->steps($report, $file);
            }
        } catch (Throwable $e) {
            $message = $e->getMessage();
            $report->fail(static fn (): string => sprintf(lang('Chyba: %s', context: 'cutover'), $message));
            if ($output->isVerbose()) {
                $output->writeln(OutputFormatter::escape((string) $e));
            }
            $this->show($output, $report, $lang);
            return self::FAILURE;
        }
        $this->show($output, $report, $lang);

        return self::SUCCESS;
    }

    /**
     * The file lists the games of this moment: a new application that still runs would store more, so it has to be
     * stopped first. Its processes hold connections to the database.
     *
     * @return bool|null True when it is stopped, false for a look while it runs, null when the command may not go on
     * @throws Exception
     */
    private function stopped(CutoverReport $report, bool $whileRunning): ?bool {
        $connections = QueryRows::fetch(
            $this->db,
            'SELECT COUNT(*) AS [n] FROM [information_schema.processlist] WHERE [db] = DATABASE() AND [id] <> CONNECTION_ID()',
        )[0]->int('n');
        if ($connections === 0) {
            return true;
        }
        if ($whileRunning) {
            $report->warn(
                static fn (): string => lang(
                    'Nová aplikace ještě běží: před návratem ji zastavte a spusťte tento příkaz znovu.',
                    context: 'cutover',
                ),
            );
            return false;
        }
        $report->fail(
            static fn (): string => sprintf(
                lang(
                    'Nová aplikace ještě běží (další spojení k databázi: %d), seznam her by nebyl úplný. Zastavte ji (docker compose stop web php) a spusťte: docker compose run --rm --entrypoint php php bin/console games:way-back. Jen k nahlédnutí přidejte --while-running.',
                    context: 'cutover',
                ),
                $connections,
            ),
        );

        return null;
    }

    /**
     * Games loaded or running now would be in neither database after going back.
     *
     * @throws Exception
     */
    private function runningGames(CutoverReport $report): void {
        $running = QueryRows::fetch(
            $this->db,
            "SELECT COUNT(*) AS [n] FROM [result_file_imports]
             WHERE [status] IN ('queued', 'processing', 'started') AND [updated_at] > NOW() - INTERVAL 30 MINUTE",
        )[0]->int('n');
        if ($running > 0) {
            $report->warn(
                static fn (): string => lang(
                    'Nějaká hra právě běží nebo se načítá. Nechte ji dohrát, zastavte novou verzi a spusťte tento příkaz znovu.',
                    context: 'cutover',
                ),
            );
        }
    }

    /**
     * Games the old database does not have, as far as is known: the ones of the unified tables stored after the cutover,
     * the ones the new version stored into the old tables of its copy, before the move or with the switch off, and every
     * game since `--since`.
     *
     * @return list<array{system: string, code: string, start: string, file: string|null, group: bool, played: bool}> By start
     * @throws Exception
     */
    private function newGames(?DateTimeImmutable $since): array {
        // No game starts that late
        $since ??= new DateTimeImmutable('9999-01-01');
        $rows = QueryRows::fetch(
            $this->db,
            "SELECT [g.system], [g.code], [g.start], [g.results_file], [g.group_id],
                    EXISTS (SELECT 1 FROM [game_players] [p] WHERE [p.game_id] = [g.id]) AS [played] FROM [games] [g]
             LEFT JOIN %n [r] ON [r.source] = %s AND [r.row_key] = CONCAT([g.id])
             WHERE ([r.row_key] IS NULL OR [g.start] >= %dt) AND [g.system] IN ('evo5', 'evo6')",
            CutoverBaseline::TABLE,
            CutoverBaseline::GAMES,
            $since,
        );
        foreach (['evo5', 'evo6'] as $system) {
            array_push(
                $rows,
                ...QueryRows::fetch(
                    $this->db,
                    'SELECT %s AS [system], [g.code], [g.start], [g.results_file], [g.id_group] AS [group_id],
                            EXISTS (SELECT 1 FROM %n [p] WHERE [p.id_game] = [g.id_game]) AS [played] FROM %n [g]
                     LEFT JOIN %n [r] ON [r.source] = %s AND [r.row_key] = CONCAT(%s, [g.id_game])
                     WHERE ([r.row_key] IS NULL OR [g.start] >= %dt) AND [g.code] IS NOT NULL AND [g.start] IS NOT NULL',
                    $system,
                    $system . '_players',
                    $system . '_games',
                    CutoverBaseline::TABLE,
                    CutoverBaseline::OLD_GAMES,
                    $system . ':',
                    $since,
                ),
            );
        }
        $games = [];
        foreach ($rows as $row) {
            // The unified one first: it has the file, when the old row is an empty one
            $games[$row->string('system') . ' ' . $row->string('code')] ??= [
                'system' => $row->string('system'),
                'code'   => $row->string('code'),
                'start'  => $row->string('start'),
                'file'   => $row->stringOrNull('results_file'),
                'group'  => $row->intOrNull('group_id') !== null,
                'played' => $row->int('played') === 1,
            ];
        }
        $games = array_values($games);
        usort($games, static fn (array $a, array $b): int => $a['start'] <=> $b['start']);

        return $games;
    }

    /**
     * Every game of this database. The old database takes the ones it lacks: which those are cannot always be told, for
     * example when the new version ran on the copy before the move.
     *
     * @return list<array{system: string, code: string, start: string}> By start
     * @throws Exception
     */
    private function allGames(): array {
        return array_map(
            static fn (LegacyRow $row): array => [
                'system' => $row->string('system'),
                'code'   => $row->string('code'),
                'start'  => $row->string('start'),
            ],
            QueryRows::fetch(
                $this->db,
                "SELECT [system], [code], [start] FROM [games] WHERE [system] IN ('evo5', 'evo6')
                 UNION SELECT 'evo5', [code], [start] FROM [evo5_games] WHERE [code] IS NOT NULL AND [start] IS NOT NULL
                 UNION SELECT 'evo6', [code], [start] FROM [evo6_games] WHERE [code] IS NOT NULL AND [start] IS NOT NULL
                 ORDER BY [start]",
            ),
        );
    }

    /**
     * Games LaserLiga has: left unsent in the old database, the old version would send its older data over them.
     *
     * @return array<string, list<string>> Codes by system
     * @throws Exception
     */
    private function sentCodes(): array {
        $codes = [];
        foreach (['evo5', 'evo6'] as $system) {
            $rows = QueryRows::fetch(
                $this->db,
                'SELECT [code] FROM [games] WHERE [system] = %s AND [synced_at] IS NOT NULL
                 UNION SELECT [code] FROM %n WHERE [sync] = 1 AND [code] IS NOT NULL',
                $system,
                $system . '_games',
            );
            $codes[$system] = array_map(static fn (LegacyRow $row): string => $row->string('code'), $rows);
        }

        return $codes;
    }

    /**
     * Empty games the old version fills from their result files, and the sent mark; running them twice stores nothing
     * twice.
     *
     * @param list<array{system: string, code: string, start: string}> $games
     * @param array<string, list<string>>                              $sent
     *
     * @return list<string>
     */
    private function statements(array $games, array $sent): array {
        $statements = [];
        foreach ($games as $game) {
            $code = self::code($game['code']);
            if (preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $game['start']) !== 1) {
                throw new RuntimeException('Unexpected start of a game: ' . $game['code'] . ' ' . $game['start']);
            }
            $table = $game['system'] . '_games';
            $statements[] = "INSERT INTO `{$table}` (`code`, `start`, `sync`) SELECT '{$code}', '{$game['start']}', 0 FROM DUAL"
                . " WHERE NOT EXISTS (SELECT 1 FROM `{$table}` WHERE `code` = '{$code}' OR `start` = '{$game['start']}')";
        }
        foreach ($sent as $system => $codes) {
            foreach (array_chunk($codes, self::CODES) as $chunk) {
                $list = implode("', '", array_map(self::code(...), $chunk));
                // A game still without its results has no end: it is not marked, and the old version sends none such
                $statements[] = "UPDATE `{$system}_games` SET `sync` = 1 WHERE `sync` = 0 AND `end` IS NOT NULL AND `code` IN ('{$list}')";
            }
        }

        return $statements;
    }

    /**
     * For the step after the import, which sets `@report`: the games that still have no players, by their result files.
     * The old import says of a file it cannot read only that it was skipped. Without `@report` they return nothing.
     *
     * @param list<array{system: string, code: string, start: string, file: string|null, group: bool, played: bool}> $games
     *
     * @return list<string>
     */
    private function emptyReport(array $games): array {
        $lines = [];
        foreach ($games as $game) {
            if ( ! $game['played']) {
                continue;
            }
            $lines[$game['system']][] = sprintf(
                "SELECT '%s' AS `code`, '%s  %s  %s %s.game' AS `line`",
                self::code($game['code']),
                $game['start'],
                $game['code'],
                $game['system'],
                str_replace(['\\', "'"], ['\\\\', "''"], $game['file'] ?? '?'),
            );
        }
        $statements = [];
        foreach ($lines as $system => $games) {
            foreach (array_chunk($games, self::CODES) as $chunk) {
                $statements[] = 'SELECT `t`.`line` FROM (' . implode(' UNION ALL ', $chunk) . ") AS `t` JOIN `{$system}_games` `g`"
                    . " ON `g`.`code` = `t`.`code` WHERE @report = 1 AND NOT EXISTS (SELECT 1 FROM `{$system}_players` `p`"
                    . ' WHERE `p`.`id_game` = `g`.`id_game`)';
            }
        }

        return $statements;
    }

    /**
     * @param list<string> $statements
     * @param list<string> $report     Statements after the transaction
     */
    private function write(array $statements, array $report, string $file): void {
        $sql = "-- LaserArenaControl: the games of the new version, for the OLD database.\n"
            . "-- Run it on the old database before the old version starts again; it can run twice.\n"
            . "START TRANSACTION;\n"
            . implode('', array_map(static fn (string $statement): string => $statement . ";\n", $statements))
            . "COMMIT;\n"
            . implode('', array_map(static fn (string $statement): string => $statement . ";\n", $report));
        if (file_put_contents($file, $sql) === false) {
            throw new RuntimeException('Cannot write ' . $file);
        }
    }

    private static function code(string $code): string {
        if (preg_match('/^[A-Za-z0-9_.-]+$/', $code) !== 1) {
            throw new RuntimeException('Unexpected code of a game: ' . $code);
        }

        return $code;
    }

    /**
     * @param list<array{system: string, code: string, start: string, file: string|null, group: bool, played: bool}> $games
     *
     * @throws Exception
     */
    private function missingFiles(CutoverReport $report, array $games): void {
        $folders = $this->resultFiles->folders();
        $missing = [];
        foreach ($games as $game) {
            if (self::resultFile($folders, $game['system'], $game['file'], $game['start']) === null) {
                $missing[] = $game['start'] . ' ' . $game['code'];
            }
        }
        if ($missing !== []) {
            $count = count($missing);
            $report->warn(
                static fn (): string => sprintf(
                    lang('U %d her chybí výsledkový soubor: ve staré verzi zůstanou prázdné.', context: 'cutover'),
                    $count,
                ),
            );
            $report->items($missing, self::SHOWN);
        }
    }

    /**
     * @param array<string, array{system: System, dir: string, readable: bool}> $folders
     *
     * @return string|null The result file of the game, if it still holds that game
     */
    private static function resultFile(array $folders, string $system, ?string $name, string $start): ?string {
        if ($name === null) {
            return null;
        }
        foreach ($folders as $folder) {
            if ($folder['system']->value !== $system) {
                continue;
            }
            $path = $folder['dir'] . $name . '.game';
            $read = is_file($path) ? ResultFiles::read($path) : null;
            if ($read === null) {
                continue;
            }
            // A later game may have taken the number of the file. The stored start may be the countdown later, as the
            // import also looks for it: an earlier version of the file may give the time the start was pressed
            $starts = [$read['start'], $read['start']->modify('+' . $read['before'] . ' seconds')];
            if (in_array($start, array_map(static fn (DateTimeImmutable $at): string => $at->format('Y-m-d H:i:s'), $starts), true)) {
                return $path;
            }
        }

        return null;
    }

    /**
     * The way back on this database: the statements of the SQL file run here, and every game they left empty is read from
     * its result file by the old import.
     *
     * @param list<string> $statements
     *
     * @throws Throwable
     */
    private function fillHere(CutoverReport $report, array $statements, OutputInterface $output): void {
        // Before the old tables change: turning the switch on again needs games:cutover
        $this->state->switchedOff();
        $run = fn () => GameSaver::whole(function () use ($statements): void {
            foreach ($statements as $statement) {
                $this->db->connection->nativeQuery($statement);
            }
        });
        $run();
        // The import would send what it reads from a file over what LaserLiga got from the new version
        $this->features->disable('liga');

        $import = $this->getApplication()?->find('games:import') ?? throw new RuntimeException('No games:import command.');
        $folders = $this->resultFiles->folders();
        // The import's own summary speaks of its queue and follow-ups, which do not run here
        $shown = $output->isVerbose() ? $output : new NullOutput();
        $before = $this->emptyGames();
        foreach ($before as $game) {
            $path = self::resultFile($folders, $game['system'], $game['file'], $game['start']);
            if ($path === null) {
                continue;
            }
            $arguments = new ArrayInput(['directory' => $path, '--force' => true]);
            $arguments->setInteractive(false);
            $import->run($arguments, $shown);
        }
        // The import takes the sent mark off the games it stores again
        $run();
        $left = $this->emptyGames();
        // What the tables hold, not what the import said
        $filled = count($before) - count($left);
        $report->ok(
            static fn (): string => sprintf(
                lang('Do starých tabulek jsem z výsledkových souborů doplnil %d her.', context: 'cutover'),
                $filled,
            ),
        );
        $empty = array_map(static fn (array $game): string => $game['start'] . ' ' . $game['code'], $left);
        if ($empty !== []) {
            $count = count($empty);
            $report->warn(
                static fn (): string => sprintf(
                    lang('Prázdné zůstaly hry (%d), jejich výsledkový soubor chybí nebo nejde načíst:', context: 'cutover'),
                    $count,
                ),
            );
            $report->items($empty, self::SHOWN);
        }
    }

    /**
     * @return list<array{system: string, code: string, start: string, file: string|null}> Games of the unified tables
     *         with players whose row of the old tables holds none
     * @throws Exception
     */
    private function emptyGames(): array {
        $games = [];
        foreach (['evo5', 'evo6'] as $system) {
            $rows = QueryRows::fetch(
                $this->db,
                'SELECT [u.code], [u.start], [u.results_file] FROM [games] [u]
                 JOIN %n [g] ON [g.code] = [u.code]
                 WHERE [u.system] = %s AND EXISTS (SELECT 1 FROM [game_players] [up] WHERE [up.game_id] = [u.id]) AND NOT EXISTS (SELECT 1 FROM %n [p] WHERE [p.id_game] = [g.id_game])',
                $system . '_games',
                $system,
                $system . '_players',
            );
            foreach ($rows as $row) {
                $games[] = [
                    'system' => $system,
                    'code'   => $row->string('code'),
                    'start'  => $row->string('start'),
                    'file'   => $row->stringOrNull('results_file'),
                ];
            }
        }

        return $games;
    }

    private function startSteps(CutoverReport $report): void {
        $report->section(static fn (): string => lang('Postup návratu:', context: 'cutover'));
        $report->info(
            static fn (): string => lang(
                'Spusťte aplikaci s vypnutým přepínačem: docker compose up -d. Přepínač znovu zapnete až po games:cutover.',
                context: 'cutover',
            ),
        );
    }

    /**
     * @param list<array{system: string, code: string, start: string, file: string|null, group: bool, played: bool}> $new
     * @param bool $here Whether the way back stays on this database: what is no game stays with it
     *
     * @throws Exception
     * @throws JsonException
     */
    private function lost(CutoverReport $report, array $new, bool $here): void {
        $report->section(
            static fn (): string => lang(
                'Po návratu bude potřeba znovu zadat (stará verze to nemá):',
                context: 'cutover',
            ),
        );
        $changes = $this->baseline->changes();
        $none = ['new' => [], 'changed' => [], 'deleted' => []];
        $games = $changes[CutoverBaseline::GAMES] ?? $none;
        // What the old version, or the new one before the move, changed in the old tables of the copy
        $old = $changes[CutoverBaseline::OLD_GAMES] ?? $none;
        unset($changes[CutoverBaseline::GAMES], $changes[CutoverBaseline::OLD_GAMES]);
        $nothing = true;

        if ($new !== []) {
            $count = count($new);
            $grouped = count(array_filter($new, static fn (array $game): bool => $game['group']));
            $report->warn(
                static fn (): string => sprintf(
                    lang('Nové hry (%d) se načtou znovu ze souborů, ale bez ručních úprav (herní mód, jména, skóre) a bez zařazení do skupin (%d her bylo ve skupině).', context: 'cutover'),
                    $count,
                    $grouped,
                ),
            );
            $nothing = false;
        }
        foreach (
            [
                'changed' => static fn (): string => lang('Starší hry upravené od převodu (%d):', context: 'cutover'),
                'deleted' => static fn (): string => lang('Smazané hry se ve staré verzi vrátí (%d):', context: 'cutover'),
            ] as $kind => $title
        ) {
            $entries = array_values(array_unique([...$games[$kind], ...$old[$kind]]));
            if ($entries !== []) {
                $count = count($entries);
                $report->warn(static fn (): string => sprintf($title(), $count));
                $report->items($entries, self::SHOWN);
                $nothing = false;
            }
        }

        $labels = CutoverBaseline::labels();
        foreach ($here ? [] : $changes as $source => $change) {
            $label = $labels[$source];
            foreach (
                [
                    'new'     => static fn (): string => lang('nové', context: 'cutover'),
                    'changed' => static fn (): string => lang('změněné', context: 'cutover'),
                    'deleted' => static fn (): string => lang('smazané', context: 'cutover'),
                ] as $kind => $word
            ) {
                $entries = $change[$kind];
                if ($entries === []) {
                    continue;
                }
                $count = count($entries);
                $report->warn(static fn (): string => sprintf('%s – %s (%d):', $label(), $word(), $count));
                $report->items($entries, self::SHOWN);
                $nothing = false;
            }
        }
        if ($nothing) {
            // On the same database what was entered beside the games is not listed, so it may not be said that nothing was
            $report->ok(
                $here
                    ? static fn (): string => lang('Hry od převodu nikdo neupravil. Ostatní, co se od převodu zadalo, zůstává v této databázi a aplikace to má dál.', context: 'cutover')
                    : static fn (): string => lang('Od převodu nikdo nic nezadal ani neupravil.', context: 'cutover'),
            );
        }
        $lost = $here ? [] : $this->baseline->lost();
        if ($lost !== []) {
            $report->info(
                static fn (): string => sprintf(
                    lang('Stará verze nedostane ani tohle, co nikdo nezadával: %s.', context: 'cutover'),
                    implode(', ', array_map(static fn (Closure $name): string => $name(), $lost)),
                ),
            );
        }
    }

    private function steps(CutoverReport $report, string $file): void {
        $name = basename($file);
        $path = escapeshellarg($file);
        $report->section(static fn (): string => lang('Postup návratu:', context: 'cutover'));
        $report->info(
            static fn (): string => sprintf(
                lang('1. V adresáři nové verze zkopírujte soubor z aplikace: docker compose cp php:%s .', context: 'cutover'),
                $path,
            ),
        );
        $report->info(static fn (): string => lang('2. Tamtéž zastavte zbytek nové verze: docker compose stop', context: 'cutover'));
        $report->info(
            static fn (): string => lang(
                '3. V adresáři staré verze: docker compose up -d db a počkejte, až databáze naběhne: docker compose exec db sh -c \'until mysqladmin ping --host=127.0.0.1 --user=root --password="$MARIADB_ROOT_PASSWORD"; do sleep 2; done\'',
                context: 'cutover',
            ),
        );
        // The commands are not translated, so that a translation cannot break them
        $load = static fn (): string => 'docker compose exec -T db sh -c \'exec mysql --user=root --password="$MARIADB_ROOT_PASSWORD" lac\' < '
            . lang('/cesta/k/nové/verzi/', context: 'cutover') . escapeshellarg($name);
        $report->info(
            static fn (): string => sprintf(
                lang('4. Tamtéž nahrajte soubor z adresáře nové verze do staré databáze: %s', context: 'cutover'),
                $load(),
            ),
        );
        // The old application stays stopped while the files are read: its cron would send games whose sent marks the
        // import has just removed. A container of its own runs no cron; the old import needs RoadRunner beside it (its
        // queue), or every file counts as failed. It exits with 0 also where files failed, so its summary is read too
        $import = 'docker compose stop php; docker compose run --rm -e FEATURE_LIGA=false --entrypoint sh php -c \''
            . 'set -o pipefail; rm -f temp/config.cache; rr serve -c .rr.yaml > temp/way-back-rr.log 2>&1 &'
            . ' for i in $(seq 60); do curl -fs -o /dev/null http://localhost:2114/health && break; sleep 1; done;'
            . ' php bin/console games:import lmx6/results | tee temp/way-back-import.log'
            . ' && grep -q "Failed: 0\\." temp/way-back-import.log; status=$?; rm -f temp/config.cache; exit $status\''
            . ' && empty=$(%s) && if [ -z "$empty" ]; then echo %s; else echo "$empty"; echo %s; fi || echo %s';
        // Loads the file again, which marks the games read by now, and prints the ones still empty
        $check = static fn (): string => 'docker compose exec -T db sh -c \'exec mysql -N --init-command="SET @report = 1" --user=root --password="$MARIADB_ROOT_PASSWORD" lac\' < '
            . lang('/cesta/k/nové/verzi/', context: 'cutover') . escapeshellarg($name);
        $report->info(
            static fn (): string => sprintf(
                lang('5. Jen když se krok 4 povedl. Stará aplikace zůstává zastavená, ať nic neodešle, a výsledky se načtou s vypnutou LaserLigou, ať je nepřepíší údaje ze souborů (EVO5: lmx/results): %s', context: 'cutover'),
                sprintf(
                    $import,
                    $check(),
                    escapeshellarg(lang('IMPORT SE POVEDL, pokračujte krokem 6', context: 'cutover')),
                    escapeshellarg(lang('HRY VÝŠE ZŮSTALY BEZ VÝSLEDKŮ, soubor chybí nebo je poškozený: nahrajte ho z konzole znovu a spusťte řádek ještě jednou, nebo pokračujte krokem 6 (zůstanou prázdné a neodešlou se)', context: 'cutover')),
                    escapeshellarg(lang('IMPORT SELHAL, aplikaci nespouštějte: opravte chybu výše a spusťte řádek znovu', context: 'cutover')),
                ),
            ),
        );
        $report->info(
            static fn (): string => sprintf(
                lang('6. Jen po úspěšném importu vraťte značky odeslání (import je smazal) a teprve potom aplikaci spusťte: %s', context: 'cutover'),
                $load()
                . sprintf(
                    ' && docker compose start && echo %s || echo %s',
                    escapeshellarg(lang('HOTOVO, stará verze běží', context: 'cutover')),
                    escapeshellarg(lang('NÁVRAT SELHAL, opravte chybu výše a spusťte řádek znovu', context: 'cutover')),
                ),
            ),
        );
        $report->info(
            static fn (): string => lang(
                'Selže-li v kroku 5 stejný soubor i podruhé, poznamenejte si ho (jeho hra zůstane ve staré verzi prázdná) a pokračujte krokem 6.',
                context: 'cutover',
            ),
        );
        $report->info(
            static fn (): string => lang(
                'Hry už odeslané do LaserLigy tam zůstanou pod stejnými kódy. Před dalším převodem vyprázdněte databázi nové verze.',
                context: 'cutover',
            ),
        );
    }

    private function show(OutputInterface $output, CutoverReport $report, string $lang): void {
        $translations = App::getInstance()->translations;
        $text = $report->render($translations, $lang);
        $output->write(OutputFormatter::escape($text));
        $folder = LOG_DIR . 'cutover/';
        if ( ! is_dir($folder) && ! mkdir($folder, 0o775, true) && ! is_dir($folder)) {
            return;
        }
        $name = $folder . date('Y-m-d-His') . '-way-back-';
        foreach (self::LANGUAGES as $short => $code) {
            file_put_contents($name . $short . '.txt', $report->render($translations, $code, whole: true));
        }
        $translations->setLang($lang);
        $output->writeln("\n" . $name . '{cs,en}.txt');
    }
}
