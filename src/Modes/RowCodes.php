<?php

declare(strict_types=1);

namespace App\Modes;

/**
 * Which mode the rows of `game_modes` stand for ({@see CentralDefinitions::codesOfRows()}).
 */
final readonly class RowCodes
{
    /**
     * @param array<int, array{code: string, preset: ?string}> $codes     By id of the row
     * @param array<int, string>                               $unknown   Rows of no mode of the release: names by id
     * @param array<int, string>                               $ambiguous Rows whose name several modes have and whose
     *                                                                    type does not decide: names by id
     */
    public function __construct(public array $codes, public array $unknown, public array $ambiguous) {
    }
}
