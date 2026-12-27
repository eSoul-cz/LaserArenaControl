<?php

declare(strict_types=1);

namespace App\Game\Application\Cutover;

use InvalidArgumentException;
use JsonException;
use Lsr\LgDomain\Migration\ArrayLegacyModeMapping;

/**
 * The mode mapping a cutover migrates with, and the file the arena keeps it in.
 */
final readonly class CutoverMapping
{
    /**
     * @param array{byTitle: array<string, array{string, string|null}>, byId: array<int, array{string, null}>}|null $proposal
     *                                                                               Not stored in the file yet
     */
    public function __construct(
        public ArrayLegacyModeMapping $mapping,
        public string                 $file,
        private ?array                $proposal = null,
        /** The file the mapping was read from, when it is another one than {@see self::$file} */
        private ?string               $source = null,
    ) {
    }

    /**
     * Puts the mapping into its file, so that a repeated run and the import use the same one.
     *
     * @throws InvalidArgumentException
     * @throws JsonException
     */
    public function store(): void {
        if ($this->proposal !== null) {
            ArenaModeMapping::write($this->proposal, $this->file);
            return;
        }
        if ($this->source !== null && $this->source !== $this->file && ! copy($this->source, $this->file)) {
            throw new InvalidArgumentException('Cannot write the mode mapping file ' . $this->file);
        }
    }
}
