<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Game\Application\Cutover\CutoverPreflight;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;

/**
 * The cutover writes `private/mode-mapping.json` under the working copy, where a developer may keep the mapping of a
 * real arena: tests that remove or write it put it aside first and back afterwards.
 */
trait KeepsArenaModeMapping
{
    #[Before]
    protected function putModeMappingAside(): void {
        // A copy left by an interrupted run is the real one: what is at the path now is a test's
        if (is_file(CutoverPreflight::MAPPING . '.kept')) {
            @unlink(CutoverPreflight::MAPPING);
        } elseif (is_file(CutoverPreflight::MAPPING)) {
            rename(CutoverPreflight::MAPPING, CutoverPreflight::MAPPING . '.kept');
        }
    }

    #[After]
    protected function putModeMappingBack(): void {
        @unlink(CutoverPreflight::MAPPING);
        if (is_file(CutoverPreflight::MAPPING . '.kept')) {
            rename(CutoverPreflight::MAPPING . '.kept', CutoverPreflight::MAPPING);
        }
    }
}
