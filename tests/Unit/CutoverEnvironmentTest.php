<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Game\Application\Cutover\CutoverPreflight;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The container is compiled once, also before `games:cutover` wrote the arena's mode mapping: the import has to be told
 * where the file will be, not whether it is there.
 */
final class CutoverEnvironmentTest extends TestCase
{
    #[Test]
    public function with_the_switch_on_the_import_looks_for_the_cutover_mapping_also_before_it_exists(): void {
        $before = [getenv('LAC_UNIFIED_GAMES'), getenv('LAC_MODE_MAPPING')];
        putenv('LAC_UNIFIED_GAMES=true');
        // Set and empty: unset, `.env` or the variables of the web server would be read instead
        putenv('LAC_MODE_MAPPING=');
        try {
            $config = require ROOT . 'config/di/environment.php';
        } finally {
            putenv($before[0] === false ? 'LAC_UNIFIED_GAMES' : 'LAC_UNIFIED_GAMES=' . $before[0]);
            putenv($before[1] === false ? 'LAC_MODE_MAPPING' : 'LAC_MODE_MAPPING=' . $before[1]);
        }

        self::assertSame(CutoverPreflight::MAPPING, $config['parameters']['modeSnapshot']['mappingFile'] ?? null);
    }
}
