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

    /**
     * @param array<string, array<string, bool|int|string|null>> $styles The columns of every style, by title
     */
    private function __construct(public string $system, public array $styles, public string $json) {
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

        return new self($data['system'], $styles, $json);
    }

    /** Tournament styles are made by hand before a tournament; LAC never changes or deletes them */
    public static function isTournamentStyle(string $title): bool {
        return mb_stripos($title, 'TURNAJ') !== false;
    }
}
