<?php

declare(strict_types=1);

namespace App\Groups\Domain;

/**
 * The name offered for a second person of one name: "Honza 2".
 */
final class Distinction
{
    /**
     * @param iterable<string> $taken The names of the group (as shown, with their labels)
     *
     * @return string The first free "<name> <n>" from 2 on, at most {@see NameKey::MAX_LENGTH} characters
     */
    public static function suggest(string $name, iterable $taken): string {
        $keys = [];
        foreach ($taken as $other) {
            $keys[NameKey::of($other)] = true;
        }
        $base = (string) preg_replace('/\s+\d+$/u', '', trim($name));
        for ($n = 2; ; $n++) {
            $number = ' ' . $n;
            $suggestion = rtrim(mb_substr($base, 0, NameKey::MAX_LENGTH - strlen($number))) . $number;
            if ( ! isset($keys[NameKey::of($suggestion)])) {
                return $suggestion;
            }
        }
    }

    /**
     * @return array{string,string|null} A suggested "Honza 2" as name and label
     */
    public static function split(string $suggestion): array {
        $space = mb_strrpos($suggestion, ' ');

        return $space === false
            ? [$suggestion, null]
            : [mb_substr($suggestion, 0, $space), mb_substr($suggestion, $space + 1)];
    }
}
