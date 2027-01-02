<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\App;

/** Names in another case, for the notices of the live screen. Highlights show a name as it is written. */
class NameInflectionService
{
    /**
     * The 2nd case where Czech leaves no doubt about it (the notices of the live screen): a single word ending in -a
     * (also a man's, "Honza" → "Honzy"), -ie, -ice, -ík, -ák or a diminutive -ek. For any other name null, so that the
     * caller words its sentence without the case. In another language the name stays as it is.
     */
    public static function czechGenitive(string $name): ?string {
        if (App::getInstance()->translations->getLangId() !== 'cs') {
            return $name;
        }
        $name = trim($name);
        if (preg_match('/^\p{L}{3,}$/u', $name) !== 1) {
            return null;
        }
        $lower = mb_strtolower($name);
        $soft = ['ď' => 'd', 'ť' => 't', 'ň' => 'n'];
        // How many letters of the end give way, and to what.
        [$cut, $ending] = match (true) {
            preg_match('/(ie|ice)$/u', $lower) === 1       => [0, ''],
            preg_match('/[ďťň]a$/u', $lower) === 1         => [2, $soft[mb_substr($lower, -2, 1)] . 'i'],
            preg_match('/[žšřčcj]a$/u', $lower) === 1      => [1, 'i'],
            preg_match('/[bdfghklmnprstvxz]a$/u', $lower) === 1 => [1, 'y'],
            preg_match('/[íá]k$/u', $lower) === 1          => [0, 'a'],
            preg_match('/[čšžsz]ek$/u', $lower) === 1      => [2, 'ka'],
            default                                        => [null, ''],
        };
        if ($cut === null) {
            return null;
        }
        // A name written in capitals gets its ending in capitals.
        if ($name === mb_strtoupper($name)) {
            $ending = mb_strtoupper($ending);
        }
        return mb_substr($name, 0, mb_strlen($name) - $cut) . $ending;
    }
}
