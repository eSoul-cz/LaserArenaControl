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
 * The arena's pods as its console styles show them: names, roles and the arena's own numbers of the pod presets. Only
 * what the styles show beyond doubt is proposed; a number or a role without such evidence stays empty for a person to fill
 * in. Pods a style has switched off show nothing.
 */
final readonly class PodProposal
{
    /** Pod preset of a base; the same number on every console seen */
    private const int BASE_TYPE = 4;

    /** The console's name of a slot with no pod */
    private const string NO_POD = 'Unnamed Unit';

    public static function from(ConsoleExport $export): PodLayout {
        $styles = [];
        foreach ($export->styles as $title => $columns) {
            $title = (string) $title;
            if ( ! ConsoleExport::isTournamentStyle($title)) {
                $styles[mb_strtoupper($title)] = $columns;
            }
        }

        $names = [];
        /** @var array<int, array<int, true>> $onWith The presets each slot was switched on with */
        $onWith = [];
        /** @var array<int, array<string, true>> $baseRoles What each base slot was shown to be */
        $baseRoles = [];
        $base = false;
        $capture = false;
        foreach ($styles as $title => $columns) {
            $format = (int) ($columns['FormatNumber'] ?? -1);
            foreach (self::slots($columns) as $slot => [$on, $type, $name, $team]) {
                if ($name !== '') {
                    $names[$slot][$name] = ($names[$slot][$name] ?? 0) + 1;
                }
                if ( ! $on) {
                    continue;
                }
                $onWith[$slot][$type] = true;
                // The console's VIP format with a capture base is a game of Capture: it shows the preset's number
                if ($format === 5 && $type === ReleaseStyles::CAPTURE_POD) {
                    $capture = true;
                }
                if ($type === self::BASE_TYPE) {
                    $base = true;
                    $baseRoles[$slot] ??= [];
                    $role = self::baseRole($name, (string) $title, $team);
                    if ($role !== null) {
                        $baseRoles[$slot][$role->value] = true;
                    }
                }
            }
        }

        [$offNumber, $mineNumber, $mineSlots] = self::mineNumbers($styles);
        $types = [];
        if ($offNumber !== null) {
            $types[0] = $offNumber;
        }
        if ($mineNumber !== null) {
            $types[PodUse::MINE] = $mineNumber;
        }
        if ($base) {
            $types[self::BASE_TYPE] = self::BASE_TYPE;
        }
        if ($capture) {
            $types[ReleaseStyles::CAPTURE_POD] = ReleaseStyles::CAPTURE_POD;
        }

        // A role is proposed when all that names it agrees and no other slot has it
        $roles = array_map(static fn (array $shown): ?string => count($shown) === 1 ? array_key_first($shown) : null, $baseRoles);
        $taken = array_count_values(array_filter($roles));

        $layout = [];
        for ($slot = 0; $slot < PodLayout::SLOTS; $slot++) {
            $name = self::mostOften($names[$slot] ?? []);
            $name = $name === null ? self::NO_POD : (string) $name;
            $role = isset($roles[$slot]) && $taken[$roles[$slot]] === 1 ? PodRole::from($roles[$slot]) : null;
            $role ??= isset($mineSlots[$slot]) ? PodRole::Mine : null;
            // A name alone is no evidence: the pod has to be switched on in some style
            $installed = ($name !== self::NO_POD && isset($onWith[$slot])) || $role !== null || isset($baseRoles[$slot]);
            // With the mines known, a named pod that is never set to a mine or to "off" is an extra one. One that was "off"
            // may be a mine switched off: a person says
            if ($role === null && $installed && $offNumber !== null && ! isset($onWith[$slot][$offNumber]) && ! isset($baseRoles[$slot])) {
                $role = PodRole::Bonus;
            }
            $layout[] = new PodSlot($slot, $name, installed: $installed, role: $role, types: $installed ? $types : []);
        }

        return new PodLayout($layout);
    }

    /**
     * The numbers of "off" and of the mine, from the styles that exist twice, with and without mines (`-BM`). Only a pod
     * that is switched on in both and set to another preset is evidence: in the one without mines it is "off", in the other
     * the mine. A pod switched off, or the same in both, says nothing. Each number only when all such pods agree.
     *
     * @param array<string, array<string, bool|int|string|null>> $styles By upper-case title
     *
     * @return array{0: ?int, 1: ?int, 2: array<int, true>} The two numbers and the slots of the mines
     */
    private static function mineNumbers(array $styles): array {
        $pairs = [];
        $slots = [];
        foreach ($styles as $title => $columns) {
            $twin = Strings::replace((string) $title, '~-BM(?=-|$)~', '');
            if ($twin === (string) $title || ! isset($styles[$twin]) || ! in_array((int) ($columns['FormatNumber'] ?? -1), [0, 1], true)) {
                continue;
            }
            $with = self::slots($styles[$twin]);
            foreach (self::slots($columns) as $slot => [$on, $type]) {
                [$twinOn, $twinType] = $with[$slot] ?? [false, $type];
                if ($on && $twinOn && $type !== $twinType && $type !== self::BASE_TYPE && $twinType !== self::BASE_TYPE) {
                    $pairs[$type . ':' . $twinType] = [$type, $twinType];
                    $slots[$slot] = true;
                }
            }
        }
        if (count($pairs) !== 1) {
            return [null, null, []];
        }
        [$off, $mine] = reset($pairs);

        return [$off, $mine, $slots];
    }

    /**
     * @param array<string, bool|int|string|null> $columns
     *
     * @return array<int, array{0: bool, 1: int, 2: string, 3: int}> On, type, name and team of every slot the style has
     */
    private static function slots(array $columns): array {
        $slots = [];
        for ($slot = 0; $slot < PodLayout::SLOTS; $slot++) {
            $n = '0' . $slot;
            if (isset($columns['MineType' . $n])) {
                $name = trim((string) ($columns['MineName' . $n] ?? ''));
                $slots[$slot] = [self::flag($columns['MineOn' . $n] ?? false), (int) $columns['MineType' . $n], $name === self::NO_POD ? '' : $name, (int) ($columns['MineTeam' . $n] ?? 0)];
            }
        }

        return $slots;
    }

    /**
     * Whether a base is the upper or the lower one: by the pod's name, else by a style "…-MZ", which has the blue team on
     * the upper base.
     */
    private static function baseRole(string $name, string $title, int $team): ?PodRole {
        $name = Strings::lower(Strings::toAscii($name));

        return match (true) {
            str_contains($name, 'hor')   => PodRole::BaseTop,
            str_contains($name, 'dol')   => PodRole::BaseBottom,
            str_ends_with($title, '-MZ') => $team === 2 ? PodRole::BaseTop : PodRole::BaseBottom,
            default                      => null,
        };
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

    private static function flag(bool|int|string|null $value): bool {
        return is_bool($value) ? $value : in_array(strtolower(trim((string) $value)), ['1', '-1', 'true'], true);
    }
}
