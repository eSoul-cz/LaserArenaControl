<?php

declare(strict_types=1);

namespace App\Groups\Domain;

/**
 * What makes two typed names one person: accents, case, spaces, punctuation and emoji don't count.
 */
final class NameKey
{
    /** The longest name anybody can type. */
    public const int MAX_LENGTH = 20;

    public static function of(string $name): string {
        throw new \LogicException('Not implemented.');
    }
}
