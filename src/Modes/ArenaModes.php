<?php

declare(strict_types=1);

namespace App\Modes;

use App\Models\System;
use Lsr\LgDomain\Mode\GameMode;
use Lsr\LgDomain\Mode\Pod\PodLayout;
use Lsr\LgDomain\Mode\ResolvedMode;

/**
 * The modes of this arena: the release's, with the arena's forks on top, and what of them is on a console.
 */
interface ArenaModes
{
    /** @return array{mode: GameMode, preset: ?string}|null What a `game_modes` row stands for; null = none */
    public function forRow(int $modeId): ?array;

    /** The row a game of the named mode is stored under: its own, else the base mode's */
    public function rowOf(string $code, ?string $preset): ?int;

    /** @return array<string, GameMode> All effective definitions, by code */
    public function all(): array;

    public function layout(): PodLayout;

    public function workingStyle(GameMode $mode): string;

    /** The plain style on the console that holds the named mode; null when it is not written there */
    public function plainStyle(System $system, GameMode $mode, ?string $preset): ?string;

    /** @return array{modeId: int, code: string, preset: ?string}|null What a style of the console stands for */
    public function ofStyle(System $system, string $title): ?array;

    /** What to offer when the game cannot be written: the plain style and how it differs from what was wanted */
    public function fallback(System $system, GameMode $mode, ?string $preset, ResolvedMode $wanted): ?Fallback;
}
