<?php

declare(strict_types=1);

namespace App\Groups\Domain;

/**
 * Names that may be one person under two spellings: one letter apart from four letters on, or one the beginning of the
 * other from three letters on. Equal names, names with a number ("Honza 2") and names that differ only in an initial
 * ("Anna K", "Anna M") are never similar.
 */
final class SimilarNames
{
    public static function similar(string $a, string $b): bool {
        return self::near(NameKey::of($a), NameKey::of($b));
    }

    /**
     * @param array<int,string>    $names     Name by person id
     * @param list<array{int,int}> $distinct  Pairs the staff marked as two different people
     * @param list<array{int,int}> $namesakes Pairs given one name by people who could not know of each other (two phones):
     *                                        the number that tells them apart is nobody's choice yet
     *
     * @return array<int,list<int>> The similar people by person id; people without one are left out
     */
    public static function among(array $names, array $distinct = [], array $namesakes = []): array {
        $keys = array_map(NameKey::of(...), $names);
        $apart = [];
        foreach ($distinct as [$a, $b]) {
            $apart[$a][$b] = $apart[$b][$a] = true;
        }
        $alike = [];
        foreach ($namesakes as [$a, $b]) {
            $alike[$a][$b] = $alike[$b][$a] = true;
        }
        $similar = [];
        foreach ($keys as $id => $key) {
            foreach ($keys as $other => $otherKey) {
                if ($id !== $other && ! isset($apart[$id][$other]) && (isset($alike[$id][$other]) || self::near($key, $otherKey))) {
                    $similar[$id][] = $other;
                }
            }
        }
        return $similar;
    }

    private static function near(string $a, string $b): bool {
        // A number is how two people of one name are told apart on purpose.
        if ($a === $b || preg_match('/\p{N}$/u', $a) === 1 || preg_match('/\p{N}$/u', $b) === 1) {
            return false;
        }
        // So is an initial: "Anna K" and "Anna M".
        if (preg_match('/^(.+ )\p{L}$/u', $a, $x) === 1 && preg_match('/^(.+ )\p{L}$/u', $b, $y) === 1 && $x[1] === $y[1]) {
            return false;
        }
        [$short, $long] = mb_strlen($a) <= mb_strlen($b) ? [$a, $b] : [$b, $a];
        $length = mb_strlen($short);
        if ($length >= 3 && str_starts_with($long, $short)) {
            return true;
        }
        return $length >= 4 && self::oneApart(mb_str_split($short), mb_str_split($long));
    }

    /**
     * One letter more, less or different, or two neighbours swapped.
     *
     * @param list<string> $short
     * @param list<string> $long
     */
    private static function oneApart(array $short, array $long): bool {
        $length = count($short);
        if (count($long) - $length > 1) {
            return false;
        }
        $i = 0;
        while ($i < $length && $short[$i] === $long[$i]) {
            $i++;
        }
        if (count($long) > $length) {
            return array_slice($short, $i) === array_slice($long, $i + 1);
        }
        return array_slice($short, $i + 1) === array_slice($long, $i + 1)
            || (
                $i + 1 < $length
                && $short[$i] === $long[$i + 1]
                && $short[$i + 1] === $long[$i]
                && array_slice($short, $i + 2) === array_slice($long, $i + 2)
            );
    }
}
