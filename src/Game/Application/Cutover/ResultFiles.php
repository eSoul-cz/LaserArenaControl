<?php

declare(strict_types=1);

namespace App\Game\Application\Cutover;

use Closure;
use DateTimeImmutable;
use Dibi\Exception;
use Lsr\Db\Connection;
use Lsr\Lg\Results\LaserMaxx\Evo5\ResultsParser;
use Lsr\LgDomain\Db\QueryRows;
use Lsr\LgDomain\Game\System;
use Lsr\LgDomain\Migration\DeathOwnTable;

/**
 * The result files of the console's share, as the cutover reads them: whether they are there, the newest game in them,
 * and what the old database lost of them.
 *
 * Only the finished games count, the ones with a start in `TIMING`. A file is read as the parser reads it: entries
 * `NAME{arguments}#`, the game mode in `STYLE`, the score rules in `SCORING`.
 */
final readonly class ResultFiles
{
    private const array SYSTEMS = [System::Evo5, System::Evo6];
    /** The folders the importer scans besides the ones of the systems */
    private const array DEFAULT_DIRS = ['evo5' => 'lmx/results', 'evo6' => 'lmx6/results'];
    private const string PREPARED = '0000.game';

    public function __construct(private Connection $db) {
    }

    /**
     * The result folders of each system that exist, each once.
     *
     * @return array<string, array{system: System, dir: string, readable: bool}> By path, ending with a slash
     * @throws Exception
     */
    public function folders(): array {
        $configured = [];
        // The type says which system it is; the name is the operator's own
        foreach (QueryRows::fetch($this->db, 'SELECT [type], [results_dir] FROM [systems]') as $row) {
            $system = System::tryFrom($row->string('type'));
            if ($system !== null && in_array($system, self::SYSTEMS, true) && $row->string('results_dir') !== '') {
                $configured[] = [$system, $row->string('results_dir')];
            }
        }
        foreach (self::SYSTEMS as $system) {
            $configured[] = [$system, self::DEFAULT_DIRS[$system->value]];
        }

        $folders = [];
        foreach ($configured as [$system, $dir]) {
            if ( ! str_starts_with($dir, '/') && preg_match('/^[a-z]:[\/\\\\]/i', $dir) !== 1) {
                $dir = ROOT . $dir;
            }
            $path = realpath($dir);
            if ($path === false || ! is_dir($path) || isset($folders[$path . '/'])) {
                continue;
            }
            $folders[$path . '/'] = ['system' => $system, 'dir' => $path . '/', 'readable' => is_readable($path)];
        }

        return $folders;
    }

    /**
     * @return list<string> Result files of a folder, without the prepared game
     */
    public static function files(string $folder): array {
        return array_values(
            array_filter(
                glob($folder . '*.game') ?: [],
                static fn (string $file): bool => ! str_ends_with($file, self::PREPARED),
            ),
        );
    }

    /**
     * The mode, start, countdown before it (seconds) and `deathOwn` of a finished game, null for a file that holds none.
     *
     * @return array{mode: string, start: DateTimeImmutable, before: int, deathOwn: int|null}|null
     */
    public static function read(string $file): ?array {
        $content = is_readable($file) ? file_get_contents($file) : false;
        if ($content === false) {
            return null;
        }
        // The conversion of the parser, so that the titles compare equal with the stored ones
        preg_match_all(ResultsParser::REGEXP, (string) mb_convert_encoding($content, 'UTF-8'), $matches);
        $mode = $start = $deathOwn = null;
        $before = 0;
        foreach ($matches[1] as $key => $name) {
            $arguments = array_map(trim(...), explode(',', $matches[2][$key]));
            if ($name === 'STYLE') {
                $mode = $arguments[0];
            } elseif ($name === 'TIMING' && isset($arguments[3])) {
                $start = DateTimeImmutable::createFromFormat('!YmdHis', $arguments[3]) ?: null;
                $before = (int) $arguments[0];
            } elseif ($name === 'SCORING' && isset($arguments[2]) && is_numeric($arguments[2])) {
                $deathOwn = (int) $arguments[2];
            }
        }

        return $mode === null || $start === null ? null : ['mode' => $mode, 'start' => $start, 'before' => $before, 'deathOwn' => $deathOwn];
    }

    /**
     * The `deathOwn` of the modes, per day, where the result files still hold it: the old database stored `hitOwn` in
     * its column. A day on which the files of one mode disagree is left out, its games stay unknown.
     *
     * @return array{table: list<array{system: string, mode: string, value: int, from: string, to: string}>, files: int,
     *         conflicts: int} The table of {@see DeathOwnTable}, the finished games read and
     *         the days left out
     *
     * @param Closure(): void|null $heartbeat Called for every file: a big archive takes long to read
     *
     * @throws Exception
     */
    public function deathOwn(?Closure $heartbeat = null): array {
        $values = [];
        $read = 0;
        foreach ($this->folders() as $folder) {
            foreach (self::files($folder['dir']) as $file) {
                if ($heartbeat !== null) {
                    $heartbeat();
                }
                $game = self::read($file);
                if ($game === null || $game['deathOwn'] === null) {
                    continue;
                }
                $read++;
                $key = $folder['system']->value . "\0" . mb_strtolower($game['mode']) . "\0" . $game['start']->format('Y-m-d');
                $values[$key][$game['deathOwn']] = [$folder['system']->value, $game['mode'], $game['start']->format('Y-m-d')];
            }
        }
        ksort($values);

        $table = [];
        $conflicts = 0;
        foreach ($values as $found) {
            if (count($found) !== 1) {
                $conflicts++;
                continue;
            }
            $value = array_key_first($found);
            [$system, $mode, $day] = $found[$value];
            $table[] = ['system' => $system, 'mode' => $mode, 'value' => $value, 'from' => $day, 'to' => $day];
        }

        return ['table' => $table, 'files' => $read, 'conflicts' => $conflicts];
    }

    /**
     * The newest start of a finished game in the files.
     *
     * @throws Exception
     */
    public function newestStart(): ?DateTimeImmutable {
        $newest = null;
        foreach ($this->folders() as $folder) {
            foreach (self::files($folder['dir']) as $file) {
                $start = self::read($file)['start'] ?? null;
                $newest = $start !== null && ($newest === null || $start > $newest) ? $start : $newest;
            }
        }

        return $newest;
    }
}
