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
        // Only accents and Hebrew points go. Vowel signs of other scripts and the Japanese voicing marks (U+3099, U+309A)
        // make another name.
        $clean = (string) preg_replace('/(?![\x{3099}\x{309A}])(?=\p{M})[\p{sc=Inherited}\p{sc=Hebrew}]/u', '', $clean);
        $clean = mb_strtolower((string) transliterator_transliterate('Latin-ASCII', $clean));
        // Transliteration turns some letters into signs: the apostrophe letter becomes an apostrophe.
        $clean = (string) preg_replace('/[\p{P}\p{S}]+/u', ' ', $clean);
        $clean = trim((string) preg_replace('/[\s\p{Z}]+/u', ' ', $clean));
        // A name without a letter keeps its emoji and signs: "🔥 2" and "⭐ 2" aren't one person.
        return preg_match('/\p{L}/u', $clean) === 1
            ? $clean
            : (string) preg_replace('/[\p{M}\p{Cf}\p{Z}\s]+/u', '', $name);
    }
}
