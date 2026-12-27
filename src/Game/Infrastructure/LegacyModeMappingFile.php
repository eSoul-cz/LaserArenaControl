<?php

declare(strict_types=1);

namespace App\Game\Infrastructure;

use InvalidArgumentException;
use JsonException;
use Lsr\LgDomain\Migration\ArrayLegacyModeMapping;
use Lsr\LgDomain\Migration\LegacyModeMapping;
use Lsr\LgDomain\Migration\NoLegacyModeMapping;
use Psr\Log\LoggerInterface;

/**
 * The owner's approved mapping of the legacy modes to the catalogue modes (`game-modes.md` §11), in the format of the
 * reference migration of lsr/lg-domain:
 * `{"byTitle": {title: [mode code, preset code or null]}, "byId": {legacy mode id: [mode code, preset code or null]}}`.
 * A mode the file does not name stays unmapped.
 */
final class LegacyModeMappingFile
{
    private const string FORMAT = 'The mode mapping must be {"byTitle": {title: [mode code, preset code or null]}, "byId": {legacy mode id: [mode code, preset code or null]}}.';

    /**
     * @throws InvalidArgumentException The file cannot be read or does not hold a mapping
     */
    public static function load(string $path): ArrayLegacyModeMapping {
        return self::parse(self::read($path), $path);
    }

    /** @throws InvalidArgumentException The file cannot be read */
    public static function read(string $path): string {
        $json = is_file($path) ? file_get_contents($path) : false;

        return $json === false ? throw new InvalidArgumentException('Cannot read the mode mapping file ' . $path) : $json;
    }

    /**
     * @param string $path Of the file the content was read from, for the messages
     *
     * @throws InvalidArgumentException The content is not a mapping
     */
    public static function parse(string $json, string $path): ArrayLegacyModeMapping {
        try {
            $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new InvalidArgumentException('The mode mapping file is not valid JSON: ' . $e->getMessage(), previous: $e);
        }
        if ( ! is_array($data) || array_diff(array_keys($data), ['byTitle', 'byId']) !== []) {
            throw new InvalidArgumentException(self::FORMAT);
        }

        $byTitle = [];
        foreach (self::entries($data['byTitle'] ?? []) as $title => $target) {
            $byTitle[(string) $title] = $target;
        }
        $byId = [];
        foreach (self::entries($data['byId'] ?? []) as $id => $target) {
            if ( ! is_int($id)) {
                throw new InvalidArgumentException(self::FORMAT);
            }
            $byId[$id] = $target;
        }

        if ($byTitle === [] && $byId === []) {
            throw new InvalidArgumentException('The mode mapping file maps no mode: ' . $path);
        }

        return new ArrayLegacyModeMapping($byTitle, $byId);
    }

    /**
     * The mapping of the application (`LAC_MODE_MAPPING`, empty for none). A file that cannot be read is logged and
     * maps nothing, so that it stops neither an import nor a change of a game.
     */
    public static function loadOrNone(string $path, LoggerInterface $logger): LegacyModeMapping {
        if ($path === '') {
            return new NoLegacyModeMapping();
        }
        try {
            return self::load($path);
        } catch (InvalidArgumentException $e) {
            $logger->warning('Games are stored without the mode mapping.', ['exception' => $e]);

            return new NoLegacyModeMapping();
        }
    }

    /**
     * @return iterable<array-key, array{string, string|null}>
     */
    private static function entries(mixed $section): iterable {
        if ( ! is_array($section)) {
            throw new InvalidArgumentException(self::FORMAT);
        }
        foreach ($section as $key => $value) {
            if (
                ! is_array($value) || ! array_is_list($value) || count($value) !== 2
                || ! is_string($value[0]) || ($value[1] !== null && ! is_string($value[1]))
            ) {
                throw new InvalidArgumentException(self::FORMAT);
            }
            yield $key => [$value[0], $value[1]];
        }
    }
}
