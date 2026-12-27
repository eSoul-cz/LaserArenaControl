<?php

declare(strict_types=1);

namespace App\Groups\Domain;

use Normalizer;

/**
 * What makes two typed names one person: accents, case, spaces, punctuation and emoji don't count.
 */
final class NameKey
{
    /** The longest name anybody can type. */
    public const int MAX_LENGTH = 20;

    public static function of(string $name): string {
        // Format characters (soft hyphen, joiners) vanish, signs and emoji only separate.
        $clean = (string) preg_replace(['/\p{Cf}+/u', '/[\p{P}\p{S}]+/u'], ['', ' '], $name);
        $clean = (string) Normalizer::normalize($clean, Normalizer::FORM_KD);
        $clean = (string) preg_replace('/\p{M}+/u', '', $clean);
        $clean = mb_strtolower((string) transliterator_transliterate('Latin-ASCII', $clean));
        $clean = trim((string) preg_replace('/[\s\p{Z}]+/u', ' ', $clean));
        // A name of emoji or signs alone is still somebody's name: two of them aren't one person.
        return $clean !== '' ? $clean : (string) preg_replace('/[\p{M}\p{Cf}\p{Z}\s]+/u', '', $name);
    }
}
