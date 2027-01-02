<?php

declare(strict_types=1);

namespace App\Modes;

use JsonException;
use UnexpectedValueException;

/**
 * A console's styles as `lmx-mdb export` and the program's `styles` command give them (`lac-profiles/1`).
 */
final readonly class ConsoleExport
{
    public const string FORMAT = 'lac-profiles/1';

    /** Music, light effects and DMX scenes: LAC never writes them, so a value there was set by somebody */
    private const string MEDIA_COLUMNS = '~^(?:Mp3|DmxScene|Effect|MusicOn)~';

    /**
     * @param array<string, array<string, bool|int|string|null>> $styles  The columns of every style, by title
     * @param list<string>                                       $columns The columns every style of a whole reading
     *                                                                    holds; none when the export does not say
     */
    private function __construct(public string $system, public array $styles, public string $json, private array $columns) {
    }

    public static function fromFile(string $file): self {
        $json = is_file($file) ? file_get_contents($file) : false;
        if ($json === false) {
            throw new UnexpectedValueException('Cannot read the file ' . $file . '.');
        }

        return self::fromJson($json);
    }

    /**
     * @param array<array-key, mixed> $data The decoded export
     */
    public static function fromArray(array $data): self {
        return self::fromJson(json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    public static function fromJson(string $json): self {
        try {
            $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new UnexpectedValueException('The export is not JSON: ' . $e->getMessage(), previous: $e);
        }
        if ( ! is_array($data) || ($data['format'] ?? null) !== self::FORMAT || ! is_string($data['system'] ?? null) || ! is_array($data['styles'] ?? null)) {
            throw new UnexpectedValueException('Not an export of console styles (' . self::FORMAT . ').');
        }
        $styles = [];
        foreach ($data['styles'] as $style) {
            $title = is_array($style) ? $style['Title'] ?? null : null;
            if ( ! is_string($title) || $title === '') {
                throw new UnexpectedValueException('A style of the export has no title.');
            }
            /** @var array<string, bool|int|string|null> $style */
            $styles[$title] = $style;
        }

        $omitted = is_array($data['omittedColumns'] ?? null) ? $data['omittedColumns'] : [];
        $columns = [];
        foreach (is_array($data['columns'] ?? null) ? $data['columns'] : [] as $column) {
            $name = is_array($column) ? $column['name'] ?? null : $column;
            if (is_string($name) && ! in_array($name, $omitted, true)) {
                $columns[] = $name;
            }
        }

        return new self($data['system'], $styles, $json, $columns);
    }

    /** The title as the console has it; a console tells titles apart without case */
    public function titleOf(string $title): ?string {
        $key = mb_strtolower($title);
        $found = array_find_key($this->styles, static fn (array $style, int|string $name): bool => mb_strtolower((string) $name) === $key);

        return $found === null ? null : (string) $found;
    }

    /**
     * Whether the style can be put back as it was: it was read with every column, and no value of it was shortened (the
     * program hides the user's folder and the players' music behind `…`, so such a value is not in the reading).
     */
    public function restorable(string $title): bool {
        $style = $this->styles[$title] ?? null;

        return $style !== null && $this->columns !== []
               && array_all($this->columns, static fn (string $column): bool => array_key_exists($column, $style))
               && ! array_any($style, static fn (bool|int|string|null $value): bool => is_string($value) && str_contains($value, '…'));
    }

    public function holdsMedia(string $title): bool {
        return array_any(
            $this->styles[$title] ?? [],
            static fn (bool|int|string|null $value, string $column): bool => preg_match(self::MEDIA_COLUMNS, $column) === 1
                && ! in_array(is_string($value) ? trim($value) : $value, [null, false, 0, '', '0', 'None'], true),
        );
    }

    /**
     * Whether the style holds every one of these values, as a write would have left them.
     *
     * @param array<string, string> $settings By column, as a write sends them
     */
    public function holds(string $title, array $settings): bool {
        $style = $this->styles[$title] ?? null;

        return $style !== null && array_all(
            $settings,
            static fn (string $written, string $column): bool => array_key_exists($column, $style) && self::same($style[$column], $written),
        );
    }

    /** What the style is, apart from its high score: a person's decision is about the style as they were shown it */
    public function fingerprint(string $title): string {
        $style = $this->styles[$title] ?? [];
        unset($style['HighScore'], $style['HighScoreName']);
        ksort($style);

        return hash('sha256', json_encode($style, JSON_THROW_ON_ERROR));
    }

    /**
     * Titles of the styles that are in only one of the two readings or hold other values.
     *
     * @return list<string>
     */
    public function differingStyles(self $other): array {
        $differing = [];
        foreach (array_keys($this->styles + $other->styles) as $title) {
            $a = $this->styles[$title] ?? null;
            $b = $other->styles[$title] ?? null;
            if ($a !== null && $b !== null) {
                ksort($a);
                ksort($b);
            }
            if ($a !== $b) {
                $differing[] = (string) $title;
            }
        }

        return $differing;
    }

    /** A value as read and as written: Yes/No columns read as true and false, numbers by their value */
    private static function same(bool|int|float|string|null $read, string $written): bool {
        if (is_bool($read)) {
            return in_array(strtolower(trim($written)), $read ? ['1', '-1', 'true'] : ['0', 'false'], true);
        }
        $read = str_replace("\r\n", "\n", (string) $read);
        $written = str_replace("\r\n", "\n", $written);

        return $read === $written || (is_numeric($read) && is_numeric($written) && (float) $read === (float) $written);
    }

    /** Tournament styles are made by hand before a tournament; LAC never changes or deletes them */
    public static function isTournamentStyle(string $title): bool {
        return mb_stripos($title, 'TURNAJ') !== false;
    }
}
