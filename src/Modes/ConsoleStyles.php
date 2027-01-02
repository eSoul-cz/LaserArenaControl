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

    public function cleaning(System $system): array {
        $systemId = self::systemId($system);
        $export = $this->store->latestBackup($systemId) ?? throw new RuntimeException('Read the console\'s styles first.');
        if ($this->store->held($systemId, $export) !== []) {
            throw new RuntimeException('LAC already writes this console; its own styles are cleaned only once, before the first write.');
        }
        $needed = [];
        foreach ($this->planned($system) as $title) {
            $needed[mb_strtolower($title)] = true;
        }
        $list = [];
        foreach (array_keys($export->styles) as $title) {
            $title = (string) $title;
            $kept = ConsoleExport::isTournamentStyle($title);
            $restorable = $export->restorable($title);
            $list[] = [
                'title'      => $title,
                'remove'     => ! $kept && $restorable,
                'kept'       => $kept,
                'restorable' => $restorable,
                'needed'     => isset($needed[mb_strtolower($title)]),
                'seen'       => $export->fingerprint($title),
            ];
        }

        return $list;
    }

    public function plan(System $system, ConsoleExport $now, array $approved = []): StylePlan {
        $systemId = self::systemId($system);
        $wanted = $this->styles($system);
        $reading = $this->store->keepBackup($systemId, $now);
        $held = $this->store->held($systemId, $now);

        // The styles of somebody's own that the person's decision still applies to, by lower-case title
        $decided = [];
        $untouched = [];
        foreach ($approved as $title => $seen) {
            $there = $now->titleOf((string) $title);
            if ($there === null || isset($held[mb_strtolower($there)])) {
                continue;
            }
            $reason = self::untouchable($now, $there) ?? ($now->fingerprint($there) === $seen ? null : 'changed');
            if ($reason === null) {
                $decided[mb_strtolower($there)] = $there;
            } else {
                $untouched[mb_strtolower($there)] = ['title' => $there, 'code' => null, 'preset' => null, 'reason' => $reason];
            }
        }

        $styles = [];
        $add = [];
        $change = [];
        $needed = [];
        foreach ($wanted as $style) {
            $key = mb_strtolower($style['title']);
            $needed[$key] = true;
            $there = $now->titleOf($style['title']);
            if ($there === null) {
                $add[] = $style['title'];
            } elseif (isset($held[$key]) || isset($decided[$key])) {
                if ( ! $now->holds($there, $style['settings'])) {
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
        foreach (array_diff_key($held, $needed) as $key => $own) {
            if ($now->restorable($own['title'])) {
                $remove[] = $own['title'];
            } else {
                $untouched[$key] = ['title' => $own['title'], 'code' => $own['code'], 'preset' => $own['preset'], 'reason' => 'partial'];
            }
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
