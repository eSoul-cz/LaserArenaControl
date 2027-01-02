<?php

declare(strict_types=1);

namespace App\Modes\Import;

/**
 * One style of a console and what of the release's modes plays it.
 */
final readonly class ImportedStyle
{
    /**
     * @param array<string, bool|int|string> $adjustments Changes for one game on top of the mode or named mode
     * @param list<ColumnDifference>         $differences Against what LAC would write for that game
     */
    public function __construct(
        public string       $title,
        public ImportStatus $status,
        public ?string      $code = null,
        public ?string      $preset = null,
        public array        $adjustments = [],
        public array        $differences = [],
    ) {
    }

    /** Differences that change how the game plays */
    public function realDifferences(): int {
        return count(array_filter($this->differences, static fn (ColumnDifference $difference): bool => ! $difference->harmless));
    }
}
