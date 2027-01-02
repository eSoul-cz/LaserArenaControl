<?php

declare(strict_types=1);

namespace App\Modes;

use App\Models\System;
use App\Models\SystemType;
use InvalidArgumentException;
use RuntimeException;

final readonly class ConsoleStyles implements ConsoleStyleSet
{
    public function __construct(private ArenaModes $modes, private ConsoleStyleStore $store) {
    }

    public function planned(System $system): array {
        return array_column($this->styles($system), 'title');
    }

    public function cleaning(System $system, ConsoleExport $now): array {
        $this->keep(self::systemId($system), $now);

        return $this->previewCleaning($system, $now);
    }

    /**
     * {@see self::cleaning()} for a look at any export, however old: nothing is kept.
     *
     * @return list<array{title: string, remove: bool, kept: bool, restorable: bool, needed: bool, seen: string}>
     *
     * @throws RuntimeException When the modes cannot be built for the arena
     */
    public function previewCleaning(System $system, ConsoleExport $now): array {
        $systemId = self::systemId($system);
        $held = $this->store->held($systemId, $now);
        // Before the first write every style is for a person to decide; after it, only the ones that need a person
        $first = $this->neverWritten($systemId, $held);
        $needed = [];
        foreach ($this->planned($system) as $title) {
            $needed[mb_strtolower($title)] = true;
        }
        $list = [];
        foreach (array_keys($now->styles) as $title) {
            $title = (string) $title;
            $key = mb_strtolower($title);
            $isNeeded = isset($needed[$key]);
            if ( ! $first && (isset($held[$key]) ? $isNeeded || ! $now->holdsMedia($title) : ! $isNeeded)) {
                continue;
            }
            $kept = ConsoleExport::isTournamentStyle($title);
            $restorable = $now->restorable($title);
            $list[] = [
                'title'      => $title,
                // Music or effects somebody added are never ticked for them
                'remove'     => $first && ! $kept && $restorable && ! $now->holdsMedia($title),
                'kept'       => $kept,
                'restorable' => $restorable,
                'needed'     => $isNeeded,
                'seen'       => $now->fingerprint($title),
            ];
        }

        return $list;
    }

    public function plan(System $system, ConsoleExport $now, array $approved = []): StylePlan {
        $systemId = self::systemId($system);
        $wanted = $this->styles($system);

        return $this->decide($systemId, $this->keep($systemId, $now), $wanted, $now, $approved);
    }

    /**
     * What a write would do to the console as `$export` shows it, for a look at any export, however old: nothing is kept
     * or recorded, and the plan cannot be sent.
     *
     * @param array<string, string> $approved
     *
     * @throws RuntimeException When the modes cannot be built for the arena or the console would not hold the styles
     */
    public function preview(System $system, ConsoleExport $export, array $approved = []): StylePlan {
        return $this->decide(self::systemId($system), null, $this->styles($system), $export, $approved);
    }

    /**
     * @param array<string, mixed> $held What the reading shows as LAC's
     */
    private function neverWritten(int $systemId, array $held): bool {
        return $held === [] && $this->store->written($systemId) === [];
    }

    /** Keeps a reading taken now, and takes from it what it shows of a write that was never confirmed */
    private function keep(int $systemId, ConsoleExport $now): int {
        $reading = $this->store->keepBackup($systemId, $now);
        $this->store->settle($systemId, $now);

        return $reading;
    }

    /**
     * @param list<array{title: string, code: string, preset: ?string, settings: array<string, string>}> $wanted
     * @param array<string, string>                                                                     $approved
     */
    private function decide(int $systemId, ?int $reading, array $wanted, ConsoleExport $now, array $approved): StylePlan {
        $held = $this->store->held($systemId, $now);
        $first = $this->neverWritten($systemId, $held);
        $needed = [];
        foreach ($wanted as $style) {
            $needed[mb_strtolower($style['title'])] = true;
        }

        // The styles a person's decision still applies to, by lower-case title: somebody's own, and LAC's with media
        $decided = [];
        $untouched = [];
        foreach ($approved as $title => $seen) {
            $there = $now->titleOf((string) $title);
            if ($there === null) {
                continue;
            }
            $key = mb_strtolower($there);
            if (isset($held[$key]) && ! $now->holdsMedia($there)) {
                continue;
            }
            // Styles that stand in nobody's way are deleted only by the first cleaning
            $reason = self::untouchable($now, $there) ?? match (true) {
                ! $first && ! isset($held[$key]) && ! isset($needed[$key]) => 'own',
                $now->fingerprint($there) !== $seen                        => 'changed',
                default                                                    => null,
            };
            if ($reason === null) {
                $decided[$key] = $there;
            } else {
                $untouched[$key] = ['title' => $there, 'code' => null, 'preset' => null, 'reason' => $reason];
            }
        }

        $styles = [];
        $add = [];
        $change = [];
        foreach ($wanted as $style) {
            $key = mb_strtolower($style['title']);
            $there = $now->titleOf($style['title']);
            if ($there === null) {
                $add[] = $style['title'];
            } elseif (isset($held[$key]) || isset($decided[$key])) {
                // A working style holds what the last load left: it changes only when what LAC writes into it does
                $loaded = ReleaseStyles::isWorkingTitle($there) && ($held[$key]['settings'] ?? null) == $style['settings'];
                if ( ! $loaded && ! $now->holds($there, $style['settings'])) {
                    $change[] = $style['title'];
                }
            } else {
                $reason = $untouched[$key]['reason'] ?? self::untouchable($now, $there) ?? 'own';
                $untouched[$key] = ['title' => $there, 'code' => $style['code'], 'preset' => $style['preset'], 'reason' => $reason];
                continue;
            }
            $styles[] = $style;
        }

        // Never a title that is also written
        $remove = array_values(array_diff_key($decided, $needed));
        foreach (array_diff_key($held, $needed, $decided) as $key => $own) {
            $reason = match (true) {
                ! $now->restorable($own['title']) => 'partial',
                $now->holdsMedia($own['title'])   => 'media',
                default                           => null,
            };
            if ($reason === null) {
                $remove[] = $own['title'];
            } else {
                $untouched[$key] ??= ['title' => $own['title'], 'code' => $own['code'], 'preset' => $own['preset'], 'reason' => $reason];
            }
        }

        // The console takes no more than this, its hand-made styles included
        $after = count($now->styles) + count($add) - count($remove);
        if ($after > self::MAX_STYLES && ($add !== [] || $change !== [] || $remove !== [])) {
            throw new RuntimeException(
                'The console would hold ' . $after . ' styles and takes ' . self::MAX_STYLES . '. Delete some that were made by hand.',
            );
        }

        return new StylePlan($reading, $styles, $remove, $add, $change, array_values($untouched), $held);
    }

    public function sending(System $system, StylePlan $plan): void {
        $this->store->intend(self::systemId($system), $plan);
    }

    public function written(System $system): void {
        $this->store->confirm(self::systemId($system));
    }

    /**
     * @return list<array{title: string, code: string, preset: ?string, settings: array<string, string>}>
     */
    private function styles(System $system): array {
        self::systemId($system);
        $layout = $this->modes->layout();
        if ( ! array_any($layout->slots, static fn ($slot): bool => $slot->installed)) {
            throw new RuntimeException('The arena\'s pods are not set up; without them no style can be built.');
        }
        $styles = ReleaseStyles::of($this->modes->all(), $layout)['styles'];
        if (count($styles) > self::MAX_STYLES - self::FREE_PLACES) {
            throw new RuntimeException(
                'The modes give ' . count($styles) . ' styles; a console holds ' . self::MAX_STYLES . ' and ' . self::FREE_PLACES
                . ' of them stay free.',
            );
        }
        $titles = [];
        foreach ($styles as $style) {
            $key = mb_strtolower($style['title']);
            if (isset($titles[$key])) {
                throw new RuntimeException('Two modes give the console style ' . $style['title'] . '.');
            }
            $titles[$key] = true;
        }

        return $styles;
    }

    /**
     * @return 'tournament'|'partial'|null Why no decision lets LAC touch the style
     */
    private static function untouchable(ConsoleExport $export, string $title): ?string {
        return match (true) {
            ConsoleExport::isTournamentStyle($title) => 'tournament',
            ! $export->restorable($title)            => 'partial',
            default                                  => null,
        };
    }

    private static function systemId(System $system): int {
        if ($system->type !== SystemType::EVO6 || $system->id === null) {
            throw new InvalidArgumentException('Only an EVO-6 console can be set up by LAC.');
        }

        return $system->id;
    }
}
