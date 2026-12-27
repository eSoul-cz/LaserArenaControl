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
        throw new \LogicException('Not implemented.');
    }
}
