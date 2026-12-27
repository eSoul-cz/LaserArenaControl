<?php

declare(strict_types=1);

namespace App\Game\Application\Cutover;

use App\Game\Infrastructure\LegacyModeMappingFile;
use Dibi\Exception;
use InvalidArgumentException;
use JsonException;
use Lsr\Db\Connection;
use Lsr\LgDomain\Db\QueryRows;
use Lsr\LgDomain\Game\System;
use Lsr\LgDomain\Migration\ArrayLegacyModeMapping;
use Lsr\LgDomain\Migration\LegacyTitle;

/**
 * The mapping of one arena's legacy modes to the catalogue modes: proposed from the approved mapping and the arena's own
 * titles, and checked against its games.
 *
 * The migration takes, in this order, an approved title, a style of deathmatch (music or scenario names), and the
 * game's old mode (`byId`). A proposal adds the titles none of these resolves and whose words say what they are: team or
 * solo deathmatch, the dark game (SWAT, Shadow, T.M.A), Survival, Revolver or Barvičky, tournaments as deathmatch.
 * Zombie, test games and titles of an arena's own games stay without a mode: they are arena-only and unrankable.
 */
final readonly class ArenaModeMapping
{
    /** The owner's approved mapping of the titles of the console profiles (`byTitle`) */
    public const string APPROVED = ROOT . 'config/cutover/approved-modes.json';
    private const array CODES = [
        'apokalypsa', 'barvicky', 'csgo', 'dm', 'gladiator', 'knp', 'naboje-solo', 'revolver-solo', 'revolver-team',
        'survival-solo', 'survival-team', 'tdm', 'tma-solo', 'tma-team', 'zakladny',
    ];
    /** The old modes of every installation, by id: the names they have to carry, and their catalogue mode */
    private const array BASE_MODES = [
        1  => [['team deathmatch'], 'tdm'],
        2  => [['deathmatch'], 'dm'],
        3  => [['csgo'], 'csgo'],
        4  => [['zakladny'], 'zakladny'],
        5  => [['barvicky'], 'barvicky'],
        6  => [['t.m.a'], 'tma-team'],
        7  => [['t.m.a - solo'], 'tma-solo'],
        8  => [['apokalypsa'], 'apokalypsa'],
        9  => [['survival'], 'survival-solo'],
        10 => [['team survival', 'tymovy survival', 'survival'], 'survival-team'],
        12 => [['100 naboju'], 'naboje-solo'],
    ];
    /** Words a deathmatch profile is named by; a title of other words is something of its own */
    private const string DEATHMATCH_WORD = '/^(\d+(bm|p|s)?|(dm|team|solo)\d*|tdm|tym|dmbm|bm|ff|s|p|t|z|y|h3s|h5s|krouzek|krouzekp|play|new|minut|minutes|copy|ez|hard|prof|vip)$/';

    public function __construct(private Connection $db) {
    }

    /**
     * @return array{byTitle: array<string, array{string, string|null}>, byId: array<int, array{string, null}>}
     * @throws Exception
     * @throws JsonException
     */
    public function propose(): array {
        $approved = self::read(self::APPROVED)['byTitle'] ?? [];
        $byId = $this->baseModes();
        $known = [];
        foreach (array_keys($approved) as $title) {
            $known[mb_strtolower((string) $title)] = true;
        }

        // Titles whose games neither an approved title, a style nor the old mode resolves, with their games by type
        $unresolved = [];
        foreach ($this->titles() as $row) {
            $title = $row['title'];
            if ($title === '' || isset($known[mb_strtolower($title)]) || LegacyTitle::isMusicOrScenarioStyle($title)) {
                continue;
            }
            if ($row['modeId'] !== null && isset($byId[$row['modeId']])) {
                continue;
            }
            $unresolved[$title][$row['type']] = ($unresolved[$title][$row['type']] ?? 0) + $row['games'];
        }

        $byTitle = $approved;
        foreach ($unresolved as $title => $types) {
            arsort($types);
            $code = self::fromWords((string) $title, array_key_first($types) === 'SOLO');
            if ($code !== null) {
                $byTitle[$title] = [$code, null];
            }
        }

        return ['byTitle' => $byTitle, 'byId' => $byId];
    }

    /**
     * @param string $json Of a mapping file, as {@see LegacyModeMappingFile::parse()} accepts it
     *
     * @return list<string> Codes of the mapping that no catalogue mode has
     * @throws JsonException
     */
    public static function unknownCodes(string $json): array {
        /** @var array{byTitle?: array<string, array{string, string|null}>, byId?: array<int, array{string, string|null}>} $data */
        $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        $codes = [];
        foreach ([...array_values($data['byTitle'] ?? []), ...array_values($data['byId'] ?? [])] as [$code]) {
            if ( ! in_array($code, self::CODES, true)) {
                $codes[$code] = $code;
            }
        }

        return array_values($codes);
    }

    /**
     * How many of the arena's legacy games the mapping gives a catalogue mode, as the migration resolves them.
     *
     * @return array{games: int, unmapped: int, titles: array<string, int>} Games, the ones without a mode, and their
     *                                                                     titles with the games of each, most first
     * @throws Exception
     */
    public function coverage(ArrayLegacyModeMapping $mapping): array {
        $games = $unmapped = 0;
        $titles = [];
        foreach ($this->titles() as $row) {
            $games += $row['games'];
            $title = $row['title'] === '' ? null : $row['title'];
            if (
                $mapping->resolve($row['system'], $title, null) !== null
                || LegacyTitle::isMusicOrScenarioStyle($title)
                || $mapping->resolve($row['system'], $title, $row['modeId']) !== null
            ) {
                continue;
            }
            $unmapped += $row['games'];
            $titles[$row['title']] = ($titles[$row['title']] ?? 0) + $row['games'];
        }
        arsort($titles);

        return ['games' => $games, 'unmapped' => $unmapped, 'titles' => $titles];
    }

    /**
     * Stores a proposal as a mapping file.
     *
     * @param array{byTitle: array<string, array{string, string|null}>, byId: array<int, array{string, null}>} $mapping
     *
     * @throws InvalidArgumentException When the file cannot be written
     * @throws JsonException
     */
    public static function write(array $mapping, string $file): void {
        $json = json_encode(
            ['byTitle' => (object) $mapping['byTitle'], 'byId' => (object) $mapping['byId']],
            JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE,
        );
        self::replace($file, $json . "\n");
    }

    /**
     * Writes a mapping file whole or not at all: a half of one would stop every later run and the import.
     *
     * @throws InvalidArgumentException When the file cannot be written
     */
    public static function replace(string $file, string $content): void {
        $written = $file . '.' . getmypid() . '.tmp';
        if (file_put_contents($written, $content) !== strlen($content) || ! rename($written, $file)) {
            if (is_file($written)) {
                unlink($written);
            }
            throw new InvalidArgumentException('Cannot write the mode mapping file ' . $file);
        }
    }

    /** The mapping of a proposal, as {@see LegacyModeMappingFile} reads it from a file.
     *
     * @param array{byTitle: array<string, array{string, string|null}>, byId: array<int, array{string, null}>} $mapping
     */
    public static function mapping(array $mapping): ArrayLegacyModeMapping {
        return new ArrayLegacyModeMapping($mapping['byTitle'], $mapping['byId']);
    }

    private static function fromWords(string $title, bool $soloGames): ?string {
        $folded = LegacyTitle::fold($title);
        // A prefix is the arena's own name for its profiles
        $folded = preg_replace('/^[^-\d]+ - /', '', $folded) ?? $folded;
        if (preg_match('/zombi|test|trenink/', $folded) === 1) {
            return null;
        }
        $words = preg_split('/[\s_.\/()\-]+/', $folded, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $team = array_any($words, static fn (string $word): bool => str_starts_with($word, 'team') || str_starts_with($word, 'tym'));
        $solo = array_any($words, static fn (string $word): bool => str_starts_with($word, 'solo'));
        $isSolo = $solo === $team ? $soloGames : $solo;

        if (preg_match('/shadow|swat|s\.w\.a\.t|(^|[^a-z])tma([^a-z]|$)/', $folded) === 1) {
            return $isSolo ? 'tma-solo' : 'tma-team';
        }
        if (str_contains($folded, 'barvi')) {
            return 'barvicky';
        }
        if (str_contains($folded, 'revolver')) {
            return $isSolo ? 'revolver-solo' : 'revolver-team';
        }
        if (str_contains($folded, 'surviv')) {
            return $isSolo ? 'survival-solo' : 'survival-team';
        }
        $deathmatch = ($team || $solo || in_array('dm', $words, true))
            && array_all($words, static fn (string $word): bool => preg_match(self::DEATHMATCH_WORD, $word) === 1);
        if ($deathmatch || str_contains($folded, 'turnaj')) {
            return $isSolo ? 'dm' : 'tdm';
        }

        return null;
    }

    /**
     * @return array<int, array{string, null}>
     * @throws Exception
     */
    private function baseModes(): array {
        $byId = [];
        foreach (QueryRows::fetch($this->db, 'SELECT [id_mode], [name] FROM [game_modes]') as $row) {
            [$names, $code] = self::BASE_MODES[$row->int('id_mode')] ?? [[], null];
            if ($code !== null && in_array(LegacyTitle::mode($row->string('name')), $names, true)) {
                $byId[$row->int('id_mode')] = [$code, null];
            }
        }
        ksort($byId);

        return $byId;
    }

    /**
     * @return list<array{system: System, title: string, modeId: int|null, type: string, games: int}>
     * @throws Exception
     */
    private function titles(): array {
        $titles = [];
        foreach ([System::Evo5, System::Evo6] as $system) {
            $rows = QueryRows::fetch(
                $this->db,
                'SELECT [mode_name], [id_mode], [game_type], COUNT(*) AS [games] FROM %n GROUP BY [mode_name], [id_mode], [game_type]',
                $system->value . '_games',
            );
            foreach ($rows as $row) {
                $titles[] = [
                    'system' => $system,
                    'title'  => $row->string('mode_name'),
                    'modeId' => $row->intOrNull('id_mode'),
                    'type'   => $row->string('game_type', 'TEAM'),
                    'games'  => $row->int('games'),
                ];
            }
        }

        return $titles;
    }

    /**
     * @return array{byTitle?: array<string, array{string, string|null}>, byId?: array<int, array{string, string|null}>}
     * @throws InvalidArgumentException When the file cannot be read or is no mapping
     * @throws JsonException
     */
    private static function read(string $file): array {
        // Checks the format
        LegacyModeMappingFile::load($file);
        /** @var array{byTitle?: array<string, array{string, string|null}>, byId?: array<int, array{string, string|null}>} $data */
        $data = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);

        return $data;
    }
}
