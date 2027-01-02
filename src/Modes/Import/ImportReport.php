<?php

declare(strict_types=1);

namespace App\Modes\Import;

use Lsr\LgDomain\Mode\Fork\ModeFork;

/**
 * What the import of a console's styles found; nothing is saved until a person approves it.
 */
final readonly class ImportReport
{
    /**
     * @param list<ImportedStyle>                        $styles       In the console's order
     * @param list<array{code: string, preset: ?string}> $notOnConsole Modes and named modes no style plays as they are
     * @param array<string, ModeFork>                    $forks        The arena's own differences of the base modes a
     *                                                                 person chose a style for, by code
     * @param array<string, string>                      $forkSources  Title of the style each fork comes from, by code
     * @param array<string, list<string>>                $notKept      Columns the chosen style differs in that cannot be kept, by code
     */
    public function __construct(public array $styles, public array $notOnConsole, public array $forks, public array $forkSources = [], public array $notKept = []) {
    }

    /**
     * @return list<ImportedStyle>
     */
    public function withStatus(ImportStatus $status): array {
        return array_values(array_filter($this->styles, static fn (ImportedStyle $style): bool => $style->status === $status));
    }
}
