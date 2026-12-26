<?php

declare(strict_types=1);

namespace App\Cli\Commands\Games;

use App\Core\App;
use App\Game\Application\Cutover\CutoverBaseline;
use App\Game\Application\Cutover\CutoverReport;
use App\Game\Application\Cutover\CutoverState;
use App\Game\Application\Cutover\ResultFiles;
use Closure;
use Dibi\Exception;
use JsonException;
use Lsr\Db\Connection;
use Lsr\LgDomain\Db\QueryRows;
use Lsr\LgDomain\Migration\Legacy\LegacyRow;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Prepares going back to the old version after the cutover. It changes nothing: it writes a SQL file for the old
 * database with the code and start of every game played since, as empty games, and says what staff entered since that
 * the old version will not have.
 *
 * The old version reads the result files again, finds each of those games by its start and fills it in under its code,
 * so printed codes keep working and LaserLiga keeps one game.
 */
class WayBackCommand extends Command
{
    private const array LANGUAGES = ['cs' => 'cs_CZ', 'en' => 'en_US'];
    private const int SHOWN = 30;

    public function __construct(
        private readonly CutoverState    $state,
        private readonly CutoverBaseline $baseline,
        private readonly ResultFiles     $resultFiles,
        private readonly Connection      $db,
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

            $file = $input->getOption('output');
            $file = is_string($file) && $file !== '' ? $file : ROOT . 'private/way-back-' . date('Y-m-d-His') . '.sql';
            $at = $record['verifiedAt']->format('j. n. Y H:i');
            $report->section(static fn (): string => sprintf(lang('Návrat ke staré verzi (převod z %s)', context: 'cutover'), $at));
            $this->runningGames($report);
            $games = $this->newGames();
            $this->sql($games, $file);
            $count = count($games);
            $report->ok(
                static fn (): string => sprintf(
                    lang('Hry od převodu: %d. Jejich kódy a časy jsou v souboru %s', context: 'cutover'),
                    $count,
                    $file,
                ),
            );
            $this->missingFiles($report, $games);
            $this->lost($report);
            $this->steps($report, $file);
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
     * Games the old database does not have: stored after the cutover.
     *
     * @return list<array{system: string, code: string, start: string, file: string|null}>
     * @throws Exception
     */
    private function newGames(): array {
        return array_map(
            static fn (LegacyRow $row): array => [
                'system' => $row->string('system'),
                'code'   => $row->string('code'),
                'start'  => $row->string('start'),
                'file'   => $row->stringOrNull('results_file'),
            ],
            QueryRows::fetch(
                $this->db,
                "SELECT [g.system], [g.code], [g.start], [g.results_file] FROM [games] [g]
                 LEFT JOIN %n [r] ON [r.source] = %s AND [r.row_key] = [g.id]
                 WHERE [r.row_key] IS NULL AND [g.system] IN ('evo5', 'evo6') ORDER BY [g.start]",
                CutoverBaseline::TABLE,
                CutoverBaseline::GAMES,
            ),
        );
    }

    /**
     * Empty games the old version fills from their result files; running it twice stores nothing twice.
     *
     * @param list<array{system: string, code: string, start: string, file: string|null}> $games
     */
    private function sql(array $games, string $file): void {
        $sql = "-- LaserArenaControl: games played after the move to the new version, for the OLD database.\n"
            . "-- Run it on the old database before the old version starts again; it can run twice.\n"
            . "START TRANSACTION;\n";
        foreach ($games as $game) {
            if (preg_match('/^[A-Za-z0-9_.-]+$/', $game['code']) !== 1 || preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $game['start']) !== 1) {
                throw new RuntimeException('Unexpected code or start of a game: ' . $game['code'] . ' ' . $game['start']);
            }
            $table = $game['system'] . '_games';
            $sql .= "INSERT INTO `{$table}` (`code`, `start`, `sync`) SELECT '{$game['code']}', '{$game['start']}', 0 FROM DUAL"
                . " WHERE NOT EXISTS (SELECT 1 FROM `{$table}` WHERE `code` = '{$game['code']}' OR `start` = '{$game['start']}');\n";
        }
        if (file_put_contents($file, $sql . "COMMIT;\n") === false) {
            throw new RuntimeException('Cannot write ' . $file);
        }
    }

    /**
     * @param list<array{system: string, code: string, start: string, file: string|null}> $games
     *
     * @throws Exception
     */
    private function missingFiles(CutoverReport $report, array $games): void {
        $folders = $this->resultFiles->folders();
        $missing = [];
        foreach ($games as $game) {
            $found = false;
            foreach ($folders as $folder) {
                if ($game['file'] === null || $folder['system']->value !== $game['system']) {
                    continue;
                }
                $path = $folder['dir'] . $game['file'] . '.game';
                $start = is_file($path) ? ResultFiles::read($path)['start'] ?? null : null;
                // A later game may have taken the number of the file
                if ($start?->format('Y-m-d H:i:s') === $game['start']) {
                    $found = true;
                    break;
                }
            }
            if ( ! $found) {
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
     * @throws Exception
     * @throws JsonException
     */
    private function lost(CutoverReport $report): void {
        $report->section(
            static fn (): string => lang(
                'Po návratu bude potřeba znovu zadat (stará verze to nemá):',
                context: 'cutover',
            ),
        );
        $changes = $this->baseline->changes();
        $games = $changes[CutoverBaseline::GAMES] ?? null;
        unset($changes[CutoverBaseline::GAMES]);
        $nothing = true;

        $groups = QueryRows::fetch(
            $this->db,
            'SELECT COUNT(*) AS [n] FROM [games] [g]
             LEFT JOIN %n [r] ON [r.source] = %s AND [r.row_key] = [g.id]
             WHERE [r.row_key] IS NULL AND [g.group_id] IS NOT NULL',
            CutoverBaseline::TABLE,
            CutoverBaseline::GAMES,
        )[0]->int('n');
        if ($games !== null && $games['new'] !== []) {
            $count = count($games['new']);
            $report->warn(
                static fn (): string => sprintf(
                    lang('Nové hry (%d) se načtou znovu ze souborů, ale bez ručních úprav (herní mód, jména, skóre) a bez zařazení do skupin (%d her bylo ve skupině).', context: 'cutover'),
                    $count,
                    $groups,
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
            $entries = $games[$kind] ?? [];
            if ($entries !== []) {
                $count = count($entries);
                $report->warn(static fn (): string => sprintf($title(), $count));
                $report->items($entries, self::SHOWN);
                $nothing = false;
            }
        }

        $labels = self::sources();
        foreach ($changes as $source => $change) {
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
            $report->ok(static fn (): string => lang('Od převodu nikdo nic nezadal ani neupravil.', context: 'cutover'));
        }
    }

    private function steps(CutoverReport $report, string $file): void {
        $name = basename($file);
        $report->section(static fn (): string => lang('Postup návratu:', context: 'cutover'));
        $report->info(static fn (): string => lang('1. V adresáři nové verze: docker compose stop', context: 'cutover'));
        $report->info(static fn (): string => lang('2. V adresáři staré verze: docker compose up -d db', context: 'cutover'));
        $report->info(
            static fn (): string => sprintf(
                lang('3. Nahrát soubor do staré databáze: docker compose exec -T db sh -c \'exec mysql --user=root --password="$MARIADB_ROOT_PASSWORD" lac\' < %s', context: 'cutover'),
                $name,
            ),
        );
        $report->info(static fn (): string => lang('4. docker compose start a zkontrolovat seznam her; stará verze načte výsledky sama.', context: 'cutover'));
        $report->info(
            static fn (): string => lang(
                'Hry už odeslané do LaserLigy tam zůstanou pod stejnými kódy. Před dalším převodem vyprázdněte databázi nové verze.',
                context: 'cutover',
            ),
        );
    }

    /** @return array<string, Closure(): string> */
    private static function sources(): array {
        return [
            'game_groups'           => static fn (): string => lang('Skupiny a jejich platby', context: 'cutover'),
            'price_groups'          => static fn (): string => lang('Cenové kategorie', context: 'cutover'),
            'tables'                => static fn (): string => lang('Stoly', context: 'cutover'),
            'print_styles'          => static fn (): string => lang('Styly tisku', context: 'cutover'),
            'print_styles_dates'    => static fn (): string => lang('Termíny stylů tisku', context: 'cutover'),
            'tips'                  => static fn (): string => lang('Tipy', context: 'cutover'),
            'settings'              => static fn (): string => lang('Nastavení', context: 'cutover'),
            'gate_types'            => static fn (): string => lang('Brány', context: 'cutover'),
            'gate_screens'          => static fn (): string => lang('Obrazovky na bránách', context: 'cutover'),
            'music'                 => static fn (): string => lang('Hudba', context: 'cutover'),
            'playlists'             => static fn (): string => lang('Playlisty', context: 'cutover'),
            'playlist_music'        => static fn (): string => lang('Skladby v playlistech', context: 'cutover'),
            'game_modes'            => static fn (): string => lang('Herní módy', context: 'cutover'),
            'game_modes_variations' => static fn (): string => lang('Varianty herních módů', context: 'cutover'),
            'players'               => static fn (): string => lang('Registrovaní hráči', context: 'cutover'),
            'leagues'               => static fn (): string => lang('Ligy', context: 'cutover'),
            'tournaments'           => static fn (): string => lang('Turnaje', context: 'cutover'),
            'tournament_teams'      => static fn (): string => lang('Turnajové týmy', context: 'cutover'),
            'tournament_players'    => static fn (): string => lang('Turnajoví hráči', context: 'cutover'),
            'tournament_games'      => static fn (): string => lang('Turnajové zápasy', context: 'cutover'),
            'systems'               => static fn (): string => lang('Herní systémy', context: 'cutover'),
            'vests'                 => static fn (): string => lang('Stavy vest', context: 'cutover'),
            'agents'                => static fn (): string => lang('PC agenti (stará verze je nepoužívá)', context: 'cutover'),
            'pack_service'          => static fn (): string => lang('Servisní záznamy vest', context: 'cutover'),
        ];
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
            file_put_contents($name . $short . '.txt', $report->render($translations, $code));
        }
        $translations->setLang($lang);
        $output->writeln("\n" . $name . '{cs,en}.txt');
    }
}
