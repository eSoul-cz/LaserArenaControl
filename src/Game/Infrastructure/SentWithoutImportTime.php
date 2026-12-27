<?php

declare(strict_types=1);

namespace App\Game\Infrastructure;

use DateTimeImmutable;
use Dibi\Exception;
use Lsr\Db\Connection;
use Lsr\LgDomain\Db\QueryRows;
use Lsr\LgDomain\Game\System;
use Lsr\LgDomain\Migration\MappedGame;
use Lsr\LgDomain\Migration\MappedGameStage;
use RuntimeException;

/**
 * A legacy game marked as sent to LaserLiga stays sent. The legacy tables know only that it was, not when: where the
 * unified game has the time already, that one stays, and a mark the way back wrote is no difference of the two. Else the
 * library takes the time of the import, which some old games lack; theirs is the end of the game, else its start.
 */
final readonly class SentWithoutImportTime implements MappedGameStage
{
    /** @param array<int, DateTimeImmutable> $sent When the games were sent, by legacy id */
    public function __construct(private array $sent = []) {
    }

    /**
     * @throws Exception
     */
    public static function of(Connection $db, System $system): self {
        $sent = [];
        foreach (
            QueryRows::fetch(
                $db,
                "SELECT [m.legacy_id], [g.synced_at] FROM [game_legacy_ids] [m] JOIN [games] [g] ON [g.id] = [m.id]
                 WHERE [m.entity] = 'game' AND [m.system] = %s AND [g.synced_at] IS NOT NULL",
                $system->value,
            ) as $row
        ) {
            $sent[$row->int('legacy_id')] = $row->date('synced_at') ?? throw new RuntimeException('No time of a sent game');
        }

        return new self($sent);
    }

    public function process(MappedGame $mapped): void {
        if ( ! $mapped->legacy->game->bool('sync')) {
            return;
        }
        $mapped->game->syncedAt = $this->sent[$mapped->legacy->game->int('id_game')]
            ?? $mapped->game->syncedAt
            ?? $mapped->game->end
            ?? $mapped->game->start;
    }
}
