<?php

declare(strict_types=1);

namespace App\Tools\GameLoading\Setup;

use Lsr\LgDomain\Mode\ResolvedMode;

/**
 * What a load of a console set up by LAC does with the mode of its game.
 */
final readonly class ConsoleSetup
{
    /**
     * @param int                        $modeId   Row of `game_modes` the game is stored under
     * @param string                     $title    Style the console is told to load
     * @param array<string, string>|null $settings The whole definition to write into the style; null: load it unchanged
     * @param array<string, mixed>       $meta     `meta.setup` of the load file
     * @param ResolvedMode               $resolved What the console plays
     * @param ?string                    $why      Why automatic modes cannot be used; null when they can
     */
    public function __construct(
        public int          $modeId,
        public string       $title,
        public ?array       $settings,
        public array        $meta,
        public ResolvedMode $resolved,
        public ?string      $why,
    ) {
    }

    /**
     * `setup` of the answer of a load.
     *
     * @return array{automatic: bool, why: ?string, notRanked: bool, reasons: list<string>}
     */
    public function answer(): array {
        return [
            'automatic' => $this->settings !== null,
            'why'       => $this->why,
            'notRanked' => ! $this->resolved->isRankable(),
            'reasons'   => $this->resolved->unrankedBy,
        ];
    }
}
