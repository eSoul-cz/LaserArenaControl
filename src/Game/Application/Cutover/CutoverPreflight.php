<?php

declare(strict_types=1);

namespace App\Game\Application\Cutover;

use App\Core\BuildInfo;
use App\Devices\DeviceType;
use App\Game\Application\UnifiedGamesSwitch;
use App\Game\Infrastructure\LegacyModeMappingFile;
use App\Services\FeatureConfig;
use Composer\InstalledVersions;
use DateTimeImmutable;
use Dibi\Exception;
use Dotenv\Dotenv;
use InvalidArgumentException;
use JsonException;
use Lsr\Db\Connection;
use Lsr\LgDomain\Db\QueryRows;
use Lsr\LgDomain\Migration\Legacy\LegacyRow;

/**
 * What has to hold before the games are moved, checked without storing anything in the database. A proposed mode
 * mapping that is refused is written to its file, to be filled in.
 */
final readonly class CutoverPreflight
{
    /** Where the cutover keeps the arena's mapping, unless `LAC_MODE_MAPPING` names another file */
    public const string MAPPING = ROOT . 'private/mode-mapping.json';
    private const string MIN_PHP = '8.5.0';
    private const string MIN_DATABASE = '10.6';
    /** Games without a catalogue mode above this share need the operator's word */
    private const float MAX_UNMAPPED = 0.05;
    /** The unified tables and the binary log of the run, in multiples of the database (measured: a fifth of it) */
    private const float SPACE_PER_BYTE = 1.0;
    private const int SPACE_RESERVE = 1_000_000_000;
    /** `.env` variables the old version did not read and the new one does */
    private const array CONNECTION_VARIABLES = ['DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_DATABASE', 'DB_USER'];
    private const array GAME_TABLES = ['evo5_games', 'evo6_games'];

    public function __construct(
        private Connection         $db,
        private ArenaModeMapping   $modes,
        private ResultFiles        $resultFiles,
        private FeatureConfig      $features,
        private UnifiedGamesSwitch $unified,
        private CutoverState       $state,
        private CutoverBaseline    $baseline,
        /** `LAC_MODE_MAPPING` */
        private string             $mappingFile,
        private string             $host,
        private string             $database,
        private string             $user,
    ) {
    }

    /**
     * @param string|null $mapping        `--mode-mapping`
     * @param bool        $acceptUnmapped Go on although more games than {@see self::MAX_UNMAPPED} get no mode
     * @param bool        $withoutFiles   Go on without the result files of the console
     *
     * @return CutoverMapping|null The mode mapping to migrate with, null when it cannot be taken
     * @throws Exception
     * @throws JsonException
     */
    public function run(CutoverReport $report, ?string $mapping, bool $acceptUnmapped, bool $withoutFiles): ?CutoverMapping {
        $report->section(static fn (): string => lang('Kontrola před převodem', context: 'cutover'));
        $this->versions($report);
        $this->connection($report);
        $tables = $this->tables();
        if (array_intersect(self::GAME_TABLES, $tables) === []) {
            $report->fail(
                static fn (): string => lang(
                    'V databázi nejsou tabulky her. Je to opravdu kopie databáze arény? Zkontrolujte DB_* v .env.',
                    context: 'cutover',
                ),
            );
            return null;
        }
        $newestLegacy = $this->legacyGames($report, $tables);
        $this->newerGames($report, $tables, $newestLegacy);
        $this->editedGames($report);
        $this->disk($report);
        $this->files($report, $newestLegacy, $withoutFiles);
        $this->importing($report, $tables);
        $this->agents($report, $tables);
        $this->printBackgrounds($report, $tables);
        if ($this->unified->enabled) {
            $report->info(
                static fn (): string => lang(
                    'Přepínač LAC_UNIFIED_GAMES je zapnutý: aplikace ukáže upozornění, dokud převod neproběhne a neprojde kontrolou.',
                    context: 'cutover',
                ),
            );
        }

        return $this->mapping($report, $mapping, $acceptUnmapped);
    }

    private function versions(CutoverReport $report): void {
        $server = QueryRows::fetch($this->db, 'SELECT VERSION() AS [version]')[0]->string('version');
        $versions = sprintf(
            'LAC %s, PHP %s, MariaDB %s, lg-domain %s, parser %s',
            BuildInfo::label(),
            PHP_VERSION,
            $server,
            InstalledVersions::getPrettyVersion('lsr/lg-domain') ?? '?',
            InstalledVersions::getPrettyVersion('lsr/lg-result-parsing') ?? '?',
        );
        $old = version_compare(PHP_VERSION, self::MIN_PHP, '<')
            || ! str_contains($server, 'MariaDB')
            || version_compare($server, self::MIN_DATABASE, '<');
        if ($old) {
            $report->fail(
                static fn (): string => sprintf(
                    lang('Nepodporované verze (potřeba PHP %s a MariaDB %s nebo novější): %s', context: 'cutover'),
                    self::MIN_PHP,
                    self::MIN_DATABASE,
                    $versions,
                ),
            );
            return;
        }
        $report->ok(static fn (): string => $versions);
    }

    private function connection(CutoverReport $report): void {
        $report->info(
            fn (): string => sprintf(
                lang('Databáze %s na serveru %s, uživatel %s.', context: 'cutover'),
                $this->database,
                $this->host,
                $this->user,
            ),
        );
        $env = is_file(ROOT . '.env') ? Dotenv::parse((string) file_get_contents(ROOT . '.env')) : [];
        $set = [];
        foreach (self::CONNECTION_VARIABLES as $variable) {
            if (isset($env[$variable]) && $env[$variable] !== '') {
                $set[] = $variable . '=' . $env[$variable];
            }
        }
        if ($set !== []) {
            $report->warn(
                static fn (): string => sprintf(
                    lang(
                        '.env obsahuje %s. Stará verze tyto řádky nečetla, nová podle nich vybírá databázi: ověřte, že je to ta s kopií arény.',
                        context: 'cutover',
                    ),
                    implode(', ', $set),
                ),
            );
        }
    }

    /**
     * @return list<string> Tables of the database
     * @throws Exception
     */
    private function tables(): array {
        return array_map(
            static fn (LegacyRow $row): string => $row->string('name'),
            QueryRows::fetch(
                $this->db,
                'SELECT [table_name] AS [name] FROM [information_schema.tables] WHERE [table_schema] = DATABASE()',
            ),
        );
    }

    /**
     * @param list<string> $tables
     *
     * @return DateTimeImmutable|null Start of the newest legacy game
     * @throws Exception
     */
    private function legacyGames(CutoverReport $report, array $tables): ?DateTimeImmutable {
        $newest = null;
        $total = 0;
        foreach (array_intersect(self::GAME_TABLES, $tables) as $table) {
            $row = QueryRows::fetch($this->db, 'SELECT COUNT(*) AS [games], MAX([start]) AS [newest] FROM %n', $table)[0];
            $games = $row->int('games');
            $total += $games;
            $start = $row->stringOrNull('newest');
            $start = $start === null ? null : new DateTimeImmutable($start);
            $newest = $start !== null && ($newest === null || $start > $newest) ? $start : $newest;
            if ($games > 0) {
                $report->ok(
                    static fn (): string => sprintf(
                        lang('%s: %d her, nejnovější %s', context: 'cutover'),
                        strtoupper(explode('_', $table)[0]),
                        $games,
                        $start?->format('j. n. Y H:i') ?? '-',
                    ),
                );
            }
        }
        if ($total === 0) {
            $report->warn(
                static fn (): string => lang(
                    'Stará databáze nemá žádné hry. U nové arény je to v pořádku, jinak zkontrolujte, že je to kopie správné databáze.',
                    context: 'cutover',
                ),
            );
        }

        return $newest;
    }

    /**
     * Refuses a database the new version already played in: moving the old games again would not keep those.
     *
     * @param list<string> $tables
     *
     * @throws Exception
     */
    private function newerGames(CutoverReport $report, array $tables, ?DateTimeImmutable $newestLegacy): void {
        if ( ! in_array('games', $tables, true) || ! in_array('game_legacy_ids', $tables, true)) {
            return;
        }
        // A game the way back wrote into the old tables is there under its code: the move leaves it as it is
        $row = QueryRows::fetch(
            $this->db,
            "SELECT SUM([m.id] IS NULL
                    AND NOT ([g.system] = 'evo5' AND EXISTS (SELECT 1 FROM [evo5_games] [o] WHERE [o.code] = [g.code]))
                    AND NOT ([g.system] = 'evo6' AND EXISTS (SELECT 1 FROM [evo6_games] [o] WHERE [o.code] = [g.code]))) AS [new],
                    MAX([g.start]) AS [newest]
             FROM [games] [g] LEFT JOIN [game_legacy_ids] [m] ON [m.entity] = 'game' AND [m.id] = [g.id]",
        )[0];
        $new = $row->int('new');
        $newest = $row->stringOrNull('newest');
        $newer = $newest !== null && ($newestLegacy === null || new DateTimeImmutable($newest) > $newestLegacy);
        if ($new > 0 || $newer) {
            $report->fail(
                static fn (): string => sprintf(
                    lang(
                        'Databáze obsahuje hry, které nejsou ve starých tabulkách (%d), převod by je nezachoval. Vracíte-li se přepínačem, spusťte nejdřív „bin/console games:way-back --switch-off“; jinak nahrajte kopii staré databáze do prázdné databáze.',
                        context: 'cutover',
                    ),
                    $new,
                ),
            );
        }
    }

    /**
     * Refuses a moved database whose games were changed in the new version since: a second move takes them from the old
     * tables again. A run that already started to do so is let finish.
     *
     * @throws Exception
     * @throws JsonException
     */
    private function editedGames(CutoverReport $report): void {
        $record = $this->state->record();
        if ($record === null || $record['state'] === CutoverState::MOVING) {
            return;
        }
        $edited = $this->baseline->editedGames();
        if ($edited === []) {
            return;
        }
        $count = count($edited);
        $report->fail(
            static fn (): string => sprintf(
                lang(
                    'Od převodu se v nové verzi změnily hry (%d), druhý převod by jejich úpravy přepsal údaji ze starých tabulek. Buď nechte přepínač vypnutý, nebo vyprázdněte databázi nové verze a nahrajte kopii znovu.',
                    context: 'cutover',
                ),
                $count,
            ),
        );
        $report->items($edited);
    }

    private function disk(CutoverReport $report): void {
        $size = (int) QueryRows::fetch(
            $this->db,
            'SELECT SUM([data_length] + [index_length]) AS [size] FROM [information_schema.tables] WHERE [table_schema] = DATABASE()',
        )[0]->float('size');
        $needed = (int) ($size * self::SPACE_PER_BYTE) + self::SPACE_RESERVE;
        // The database's volume is on the same disk as the application's in the arena's stack
        $free = disk_free_space(ROOT . 'private');
        $free = $free === false ? null : (int) $free;
        $text = static fn (): string => sprintf(
            lang('Databáze má %s, volno je %s (potřeba %s).', context: 'cutover'),
            self::bytes($size),
            $free === null ? '?' : self::bytes($free),
            self::bytes($needed),
        );
        if ($free !== null && $free < $needed) {
            $report->fail($text);
            return;
        }
        $report->ok($text);
    }

    private function files(CutoverReport $report, ?DateTimeImmutable $newestLegacy, bool $withoutFiles): void {
        try {
            $folders = $this->resultFiles->folders();
        } catch (Exception) {
            // The systems table is older than the result folders: nothing to read them from
            $folders = [];
        }
        $readable = 0;
        foreach ($folders as $folder) {
            $count = $folder['readable'] ? count(ResultFiles::files($folder['dir'])) : 0;
            $readable += $count;
            $line = static fn (): string => sprintf(
                lang('Výsledkové soubory v %s: %d', context: 'cutover'),
                $folder['dir'],
                $count,
            );
            if ( ! $folder['readable']) {
                $unreadable = static fn (): string => sprintf(lang('Složku s výsledky %s nelze číst.', context: 'cutover'), $folder['dir']);
                $withoutFiles ? $report->warn($unreadable) : $report->fail($unreadable);
            } else {
                $report->ok($line);
            }
        }
        if ($readable === 0) {
            $text = static fn (): string => lang(
                'Nenašel jsem žádné výsledkové soubory. Zkontrolujte, že je připojené sdílení s konzolí (lmx, lmx6).',
                context: 'cutover',
            );
            $withoutFiles ? $report->warn($text) : $report->fail($text);
            return;
        }
        $newestFile = $this->resultFiles->newestStart();
        if ($newestFile !== null && $newestLegacy !== null && $newestFile->getTimestamp() > $newestLegacy->getTimestamp() + 3600) {
            $report->warn(
                static fn (): string => sprintf(
                    lang(
                        'Výsledkové soubory mají novější hru (%s) než databáze (%s): byla stará verze zastavená před kopií databáze? Tyto hry se po zapnutí načtou ze souborů s novými kódy.',
                        context: 'cutover',
                    ),
                    $newestFile->format('j. n. Y H:i'),
                    $newestLegacy->format('j. n. Y H:i'),
                ),
            );
        }
    }

    /**
     * @param list<string> $tables
     *
     * @throws Exception
     */
    private function importing(CutoverReport $report, array $tables): void {
        $busy = 0;
        if (in_array('result_file_imports', $tables, true)) {
            // `updated_at` is the database's own time
            $busy = QueryRows::fetch(
                $this->db,
                "SELECT COUNT(*) AS [busy] FROM [result_file_imports]
                 WHERE [status] IN ('queued', 'processing') AND [updated_at] > NOW() - INTERVAL 10 MINUTE",
            )[0]->int('busy');
        }
        // `import_time` is the application's local time, the database of the stacks runs on UTC
        $recent = new DateTimeImmutable('-5 minutes');
        foreach (array_intersect(self::GAME_TABLES, $tables) as $table) {
            $busy += QueryRows::fetch(
                $this->db,
                'SELECT COUNT(*) AS [busy] FROM %n WHERE [import_time] > %dt',
                $table,
                $recent,
            )[0]->int('busy');
        }
        if ($busy > 0) {
            $report->fail(
                static fn (): string => lang(
                    'Právě se načítají výsledky. Zastavte starou i novou aplikaci (kromě databáze) a zkuste to za 10 minut.',
                    context: 'cutover',
                ),
            );
        }
    }

    /**
     * @param list<string> $tables
     *
     * @throws Exception
     */
    private function agents(CutoverReport $report, array $tables): void {
        if ( ! $this->features->isFeatureEnabled('agentcontrol')) {
            return;
        }
        $agents = in_array('devices', $tables, true)
            ? QueryRows::fetch(
                $this->db,
                'SELECT COUNT(*) AS [agents] FROM [devices] WHERE [type] = %s AND [revoked_at] IS NULL',
                DeviceType::AGENT->value,
            )[0]->int('agents')
            : 0;
        if ($agents === 0) {
            $report->warn(
                static fn (): string => lang(
                    'Ovládání přes agenta je zapnuté, ale žádný agent nemá token. Po převodu spusťte „bin/console agent:register“ a token zadejte do agenta.',
                    context: 'cutover',
                ),
            );
            return;
        }
        $report->ok(static fn (): string => sprintf(lang('PC agenti s tokenem: %d', context: 'cutover'), $agents));
    }

    /**
     * The images hold only their own assets: a background an old installation added to its code is gone after the move.
     *
     * @param list<string> $tables
     *
     * @throws Exception
     */
    private function printBackgrounds(CutoverReport $report, array $tables): void {
        if ( ! in_array('print_styles', $tables, true)) {
            return;
        }
        $missing = [];
        foreach (QueryRows::fetch($this->db, 'SELECT [name], [bg], [bg_landscape] FROM [print_styles]') as $row) {
            foreach ([$row->string('bg'), $row->string('bg_landscape')] as $path) {
                if ($path !== '' && ! is_file(ROOT . $path)) {
                    $missing[] = $row->string('name') . ': ' . $path;
                }
            }
        }
        if ($missing === []) {
            return;
        }
        $report->warn(
            static fn (): string => lang(
                'Chybí soubory pozadí tisku. Po převodu je nahrajte v Nastavení tisku (ze starého kódu aplikace), jinak tisk s tímto stylem skončí chybou:',
                context: 'cutover',
            ),
        );
        $report->items($missing);
    }

    /**
     * @throws Exception
     * @throws JsonException
     */
    private function mapping(CutoverReport $report, ?string $option, bool $acceptUnmapped): ?CutoverMapping {
        // `LAC_MODE_MAPPING` when the operator named a file of their own; the import reads that one
        $named = in_array($this->mappingFile, ['', self::MAPPING], true) ? null : $this->mappingFile;
        if ($option !== null && $named !== null && realpath($option) !== realpath($named)) {
            $report->fail(
                static fn (): string => sprintf(
                    lang('--mode-mapping se liší od LAC_MODE_MAPPING (%s), ze kterého bude číst import.', context: 'cutover'),
                    $named,
                ),
            );
            return null;
        }
        $file = $option ?? $named ?? (is_file(self::MAPPING) ? self::MAPPING : null);
        $proposal = $content = null;
        try {
            if ($file === null) {
                $proposal = $this->modes->propose();
                $mapping = ArenaModeMapping::mapping($proposal);
                $file = self::MAPPING;
                $report->info(
                    static fn (): string => sprintf(
                        lang('Přiřazení herních módů ještě není, navrhuji ho z her této arény (uloží se do %s).', context: 'cutover'),
                        self::MAPPING,
                    ),
                );
            } else {
                $content = LegacyModeMappingFile::read($file);
                $mapping = LegacyModeMappingFile::parse($content, $file);
                $unknown = ArenaModeMapping::unknownCodes($content);
                if ($unknown !== []) {
                    $report->fail(
                        static fn (): string => sprintf(
                            lang('Soubor %s má neznámé kódy módů: %s', context: 'cutover'),
                            $file,
                            implode(', ', $unknown),
                        ),
                    );
                    return null;
                }
                $report->info(static fn (): string => sprintf(lang('Přiřazení herních módů ze souboru %s.', context: 'cutover'), $file));
            }
        } catch (InvalidArgumentException $e) {
            $message = $e->getMessage();
            $report->fail(static fn (): string => $message);
            return null;
        }

        $coverage = $this->modes->coverage($mapping);
        $share = $coverage['games'] === 0 ? 0.0 : $coverage['unmapped'] / $coverage['games'];
        $line = static fn (): string => sprintf(
            lang('Herní mód z katalogu dostane %d z %d her (bez módu %s %%).', context: 'cutover'),
            $coverage['games'] - $coverage['unmapped'],
            $coverage['games'],
            number_format($share * 100, 1),
        );
        $titles = [];
        foreach ($coverage['titles'] as $title => $games) {
            $titles[] = ($title === '' ? '?' : $title) . ' (' . $games . ')';
        }
        if ($share <= self::MAX_UNMAPPED) {
            $report->ok($line);
        } elseif ($acceptUnmapped) {
            $report->warn($line);
        } else {
            $report->fail($line);
            $report->info(
                static fn (): string => sprintf(
                    lang(
                        'Doplňte tyto názvy do %s (kód módu: tdm, dm, tma-team, tma-solo …), nebo spusťte znovu s --accept-unmapped. Hry bez módu zůstanou mimo žebříčky.',
                        context: 'cutover',
                    ),
                    $file,
                ),
            );
            if ($proposal !== null) {
                // The file the line above tells to fill in
                ArenaModeMapping::write($proposal, $file);
            }
        }
        if ($titles !== []) {
            $report->info(static fn (): string => lang('Názvy her bez módu (počet her):', context: 'cutover'));
            $report->items($titles, 15);
        }

        // Without `LAC_MODE_MAPPING` the import reads the default file: the mapping the games are moved with goes there
        $target = $named ?? self::MAPPING;

        return new CutoverMapping($mapping, $target, $proposal, $file === $target ? null : $content);
    }

    public static function bytes(int $bytes): string {
        return $bytes >= 1_000_000_000 ? number_format($bytes / 1e9, 1) . ' GB' : number_format($bytes / 1e6) . ' MB';
    }
}
