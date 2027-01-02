<?php

declare(strict_types=1);

namespace App\Modes\Import;

use App\Modes\ConsoleExport;
use App\Modes\ReleaseStyles;
use Lsr\LgDomain\Mode\Pod\PodLayout;
use Lsr\LgDomain\Mode\Pod\PodRole;
use Lsr\LgDomain\Mode\Pod\PodSlot;
use Lsr\LgDomain\Mode\Pod\PodUse;
use Nette\Utils\Strings;

/**
 * The arena's pods as its console styles show them: names, roles and the arena's own numbers of the pod presets. A
 * person checks it before it is saved.
 */
final readonly class PodProposal
{
    /** Pod presets of a base (4) and of a capture base (8); the same numbers on every console seen */
    private const array BASE_TYPES = [4, 8];

    /** The console's name of a slot with no pod */
    private const string NO_POD = 'Unnamed Unit';

    public static function from(ConsoleExport $export): PodLayout {
        $names = [];
        $off = [];
        $mine = [];
        $mineSlots = [];
        $capture = false;
        /** @var array<int, array{name: string, team: int, title: string}> $bases */
        $bases = [];
        foreach ($export->styles as $title => $columns) {
            $title = (string) $title;
            if (ConsoleExport::isTournamentStyle($title)) {
                continue;
            }
            $slots = [];
            $hasBase = false;
            for ($slot = 0; $slot < PodLayout::SLOTS; $slot++) {
                $n = '0' . $slot;
                if ( ! isset($columns['MineType' . $n])) {
                    continue;
                }
                $name = trim((string) ($columns['MineName' . $n] ?? ''));
                $slots[$slot] = [self::flag($columns['MineOn' . $n] ?? false), (int) $columns['MineType' . $n], $name];
                if ($name !== '') {
                    $names[$slot][$name] = ($names[$slot][$name] ?? 0) + 1;
                }
                // The console's VIP format with a capture base is a game of Capture: it shows the preset's number
                if ((int) ($columns['FormatNumber'] ?? -1) === 5 && (int) $columns['MineType' . $n] === ReleaseStyles::CAPTURE_POD) {
                    $capture = true;
                }
                if (in_array((int) $columns['MineType' . $n], self::BASE_TYPES, true)) {
                    $hasBase = true;
                    $bases[$slot] ??= ['name' => $name, 'team' => (int) ($columns['MineTeam' . $n] ?? 0), 'title' => $title];
                }
            }
            // Bases say nothing about where the mines are, nor do kinds of game other than a deathmatch
            if ($hasBase || ! in_array((int) ($columns['FormatNumber'] ?? -1), [0, 1], true)) {
                continue;
            }
            $withoutMines = preg_match('~-BM(-|$)~i', $title) === 1;
            foreach ($slots as $slot => [$on, $type]) {
                if ( ! $on) {
                    continue;
                }
                if ($withoutMines) {
                    $off[$type] = ($off[$type] ?? 0) + 1;
                } else {
                    $mine[$type] = ($mine[$type] ?? 0) + 1;
                    $mineSlots[$slot] = true;
                }
            }
        }

        $offNumber = self::mostOften($off) ?? 0;
        unset($mine[$offNumber]);
        $types = [0 => $offNumber, PodUse::MINE => self::mostOften($mine) ?? PodUse::MINE];
        if ($capture) {
            $types[ReleaseStyles::CAPTURE_POD] = ReleaseStyles::CAPTURE_POD;
        }
        $baseRoles = self::baseRoles($bases);

        $layout = [];
        for ($slot = 0; $slot < PodLayout::SLOTS; $slot++) {
            $name = self::mostOften($names[$slot] ?? []);
            $name = $name === null ? self::NO_POD : (string) $name;
            $role = $baseRoles[$slot] ?? (isset($mineSlots[$slot]) ? PodRole::Mine : null);
            $installed = $name !== self::NO_POD || $role !== null;
            $layout[] = new PodSlot($slot, $name, installed: $installed, role: $role ?? ($installed ? PodRole::Bonus : null), types: $installed ? $types : []);
        }

        return new PodLayout($layout);
    }

    /**
     * Which base slot is the upper one: by the slot's name in the style with bases, else by the style "…-MZ", which has the
     * blue team on the upper base.
     *
     * @param array<int, array{name: string, team: int, title: string}> $bases
     *
     * @return array<int, PodRole>
     */
    private static function baseRoles(array $bases): array {
        ksort($bases);
        $roles = [];
        foreach ($bases as $slot => $base) {
            $name = Strings::lower(Strings::toAscii($base['name']));
            $roles[$slot] = match (true) {
                str_contains($name, 'hor')                       => PodRole::BaseTop,
                str_contains($name, 'dol')                       => PodRole::BaseBottom,
                str_ends_with(mb_strtoupper($base['title']), 'MZ') => $base['team'] === 2 ? PodRole::BaseTop : PodRole::BaseBottom,
                default                                          => count($roles) === 0 ? PodRole::BaseTop : PodRole::BaseBottom,
            };
        }

        return $roles;
    }

    /**
     * @template K of int|string
     *
     * @param array<K, int> $counts
     *
     * @return K|null The key counted most often
     */
    private static function mostOften(array $counts): int|string|null {
        if ($counts === []) {
            return null;
        }
        arsort($counts);

        return array_key_first($counts);
    }

    private static function flag(bool|int|string $value): bool {
        return is_bool($value) ? $value : in_array(strtolower(trim((string) $value)), ['1', '-1', 'true'], true);
    }
}
