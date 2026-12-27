<?php

declare(strict_types=1);

namespace App\Groups\Domain;

/**
 * Names that may be one person under two spellings: one letter apart from four letters on, or one the beginning of the
 * other from three letters on. Equal names and names with a number ("Honza 2") are never similar.
 */
final class SimilarNames
{
    public static function similar(string $a, string $b): bool {
        throw new \LogicException('Not implemented.');
    }

    /**
     * @param array<int,string>    $names    Name by person id
     * @param list<array{int,int}> $distinct Pairs the staff marked as two different people
     *
     * @return array<int,list<int>> The similar people by person id; people without one are left out
     */
    public static function among(array $names, array $distinct = []): array {
        throw new \LogicException('Not implemented.');
    }
}
