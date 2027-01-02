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

    public function wanted(System $system, array $removing = []): array {
        $styles = $this->styles($system);
        $this->refuseForeign(self::systemId($system), $styles, $removing);

        return $styles;
    }

    public function planned(System $system): array {
        return array_column($this->styles($system), 'title');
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
        $systemId = self::systemId($system);
        if ($this->store->written($systemId) !== []) {
            throw new RuntimeException('LAC already writes this console; its own styles are cleaned only once, before the first write.');
        }
        $export = $this->store->latestBackup($systemId) ?? throw new RuntimeException('Read the console\'s styles first.');
        $list = [];
        foreach (array_keys($export->styles) as $title) {
            $title = (string) $title;
            $kept = ConsoleExport::isTournamentStyle($title);
            $restorable = $export->restorable($title);
            $list[] = ['title' => $title, 'remove' => ! $kept && $restorable, 'kept' => $kept, 'restorable' => $restorable];
        }

        return $list;
    }

    public function verifyBackup(System $system, ConsoleExport $readAgain): void {
        $backup = $this->store->latest(self::systemId($system)) ?? throw new RuntimeException('Read the console\'s styles first.');
        $different = $backup['export']->differingStyles($readAgain);
        if ($different !== []) {
            throw new RuntimeException(
                'The console is not as it was when its styles were kept (' . implode(', ', array_slice($different, 0, 5))
                . (count($different) > 5 ? ', …' : '') . '). Keep them again.',
            );
        }
        $this->store->markVerified($backup['id']);
    }

    public function written(System $system, array $removed): void {
        $styles = array_map(
            static fn (array $style): array => [
                'title'  => $style['title'],
                'code'   => $style['code'],
                'preset' => $style['preset'],
                'hash'   => self::hash($style['settings']),
            ],
            $this->styles($system),
        );
        $this->store->record(self::systemId($system), $styles, $removed);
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
     * Nothing LAC did not write is written over, and nothing of it is deleted unless the kept reading can put it back.
     *
     * @param list<array{title: string, code: string, preset: ?string, settings: array<string, string>}> $styles
     * @param list<string>                                                                               $removing
     */
    private function refuseForeign(int $systemId, array $styles, array $removing): void {
        $backup = $this->store->latest($systemId)
                  ?? throw new RuntimeException('Read the console\'s styles first; without that LAC cannot tell which are somebody\'s own.');
        $foreign = $this->store->foreignTitles($systemId);
        $written = $this->store->written($systemId);
        foreach ($removing as $title) {
            $key = mb_strtolower($title);
            if (isset($written[$key])) {
                continue;
            }
            $problem = match (true) {
                ! isset($foreign[$key])                          => 'is not in the kept reading of the console',
                ConsoleExport::isTournamentStyle($title)         => 'is a tournament style',
                ! $backup['export']->restorable($foreign[$key]) => 'was read only in part, so it could not be put back',
                ! $backup['verified']                            => 'may be deleted only after the console was read once more and matched the kept reading',
                default                                          => null,
            };
            if ($problem !== null) {
                throw new RuntimeException('The style ' . $title . ' is not deleted: it ' . $problem . '.');
            }
            unset($foreign[$key]);
        }
        foreach ($styles as $style) {
            if (isset($foreign[mb_strtolower($style['title'])])) {
                throw new RuntimeException('The console holds a style ' . $style['title'] . ' that LAC did not write; rename the named mode or that style.');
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
