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

    public function wanted(System $system): array {
        $systemId = self::systemId($system);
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
        $this->refuseHandMadeTitles($systemId, $styles);

        return $styles;
    }

    public function changes(System $system): array {
        $written = $this->store->written(self::systemId($system));
        $add = [];
        $change = [];
        foreach ($this->wanted($system) as $style) {
            $key = mb_strtolower($style['title']);
            if ( ! isset($written[$key])) {
                $add[] = $style['title'];
            } elseif ($written[$key]['hash'] !== self::hash($style['settings'])) {
                $change[] = $style['title'];
            }
            unset($written[$key]);
        }

        return ['add' => $add, 'change' => $change, 'remove' => array_column($written, 'title')];
    }

    public function cleaning(System $system): array {
        $export = $this->store->latestBackup(self::systemId($system))
                  ?? throw new RuntimeException('Read the console\'s styles first.');
        $wanted = [];
        foreach ($this->wanted($system) as $style) {
            $wanted[mb_strtolower($style['title'])] = true;
        }
        $list = [];
        foreach (array_keys($export->styles) as $title) {
            $title = (string) $title;
            $kept = ConsoleExport::isTournamentStyle($title);
            $list[] = ['title' => $title, 'remove' => ! $kept && ! isset($wanted[mb_strtolower($title)]), 'kept' => $kept];
        }

        return $list;
    }

    public function written(System $system, array $removed): void {
        $styles = array_map(
            static fn (array $style): array => [
                'title'  => $style['title'],
                'code'   => $style['code'],
                'preset' => $style['preset'],
                'hash'   => self::hash($style['settings']),
            ],
            $this->wanted($system),
        );
        $this->store->record(self::systemId($system), $styles, $removed);
    }

    /**
     * A named mode must not take the title of a style somebody made by hand: a `sync` would write over it. Before the
     * first set-up every hand-made style but the tournament ones is cleaned away.
     *
     * @param list<array{title: string, code: string, preset: ?string, settings: array<string, string>}> $styles
     */
    private function refuseHandMadeTitles(int $systemId, array $styles): void {
        $written = $this->store->written($systemId);
        if ($written === []) {
            return;
        }
        $export = $this->store->latestBackup($systemId);
        $handMade = [];
        foreach (array_keys($export->styles ?? []) as $title) {
            $key = mb_strtolower((string) $title);
            if ( ! isset($written[$key])) {
                $handMade[$key] = true;
            }
        }
        foreach ($styles as $style) {
            if (isset($handMade[mb_strtolower($style['title'])])) {
                throw new RuntimeException('The console holds a style ' . $style['title'] . ' made by hand; rename the named mode or that style.');
            }
        }
    }

    /**
     * @param array<string, string> $settings
     */
    private static function hash(array $settings): string {
        ksort($settings);

        return hash('sha256', json_encode($settings, JSON_THROW_ON_ERROR));
    }

    private static function systemId(System $system): int {
        if ($system->type !== SystemType::EVO6 || $system->id === null) {
            throw new InvalidArgumentException('Only an EVO-6 console can be set up by LAC.');
        }

        return $system->id;
    }
}
