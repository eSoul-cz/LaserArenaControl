<?php

declare(strict_types=1);

namespace App\Modes\Import;

/**
 * A column of a console style that the release's mode writes otherwise.
 */
final readonly class ColumnDifference
{
    /**
     * @param string|null $console  The style's value; null = empty
     * @param string|null $release  The value LAC writes; null = LAC leaves the column as the console has it
     * @param bool        $harmless A value of something that is off in both (a pod, the hit streak), or only a pod's name
     */
    public function __construct(
        public string  $column,
        public ?string $console,
        public ?string $release,
        public bool    $harmless = false,
    ) {
    }
}
