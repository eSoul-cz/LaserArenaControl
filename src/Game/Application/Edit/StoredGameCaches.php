<?php

declare(strict_types=1);

namespace App\Game\Application\Edit;

use App\Game\Application\Query\GameIndex;
use App\Models\GameGroup;
use Lsr\Caching\Cache;
use Lsr\LgDomain\Game\Game;
use Lsr\Orm\Exceptions\ModelNotFoundException;
use Nette\Caching\Cache as NetteCache;

/**
 * What was made of a stored game and is made again after it changed: cached lists and pages, its groups and its printed
 * results.
 */
final readonly class StoredGameCaches
{
    public function __construct(private Cache $cache) {
    }

    public function forget(Game $game, ?int ...$groups): void {
        $key = 'games/' . $game->system->value . '/' . $game->id;
        $this->cache->remove($key);
        $this->cache->clean([
            NetteCache::Tags => [
                ...GameIndex::CACHE_TAGS,
                'games/' . $game->system->value,
                $key,
                'games/' . $game->code,
                'games/' . $game->start->format('Y-m-d'),
                'games/' . $game->start->format('Y-m'),
                'games/' . $game->start->format('Y'),
            ],
        ]);
        foreach (array_unique(array_filter($groups)) as $group) {
            try {
                GameGroup::get($group)->clearCache();
            } catch (ModelNotFoundException) {
            }
        }
        foreach (glob(TMP_DIR . 'results/' . $game->code . '*') ?: [] as $file) {
            @unlink($file);
        }
    }
}
