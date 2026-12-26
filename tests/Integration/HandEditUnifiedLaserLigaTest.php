<?php

declare(strict_types=1);

namespace Tests\Integration;

use Generator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\HandEdits\EditsStoredGames;

/**
 * {@see HandEditLaserLigaTest} with the switch to the unified game tables on: every change queues the game in the
 * outbox in its own transaction, the recalculation of skill too.
 */
final class HandEditUnifiedLaserLigaTest extends TestCase
{
    use EditsStoredGames;

    /** @return Generator<string, array{string}> */
    public static function changes(): Generator {
        yield 'change to solo' => ['solo'];
        yield 'change between team modes' => ['mode'];
        yield 'recalculation of scores' => ['recalcScores'];
        yield 'recalculation of skill' => ['recalcSkill'];
        yield 'change of the group' => ['group'];
    }

    #[Test]
    #[DataProvider('changes')]
    public function a_change_queues_the_game_for_liga_at_once(string $change): void {
        $this->arrange(['game' => self::TEAM_EVO5]);
        $group = $this->newGroup('Hand edit group');
        $this->switchOutboxOn();

        [$action, $body] = match ($change) {
            'solo' => ['changeMode', ['mode' => self::DEATHMATCH]],
            'mode' => ['changeMode', ['mode' => self::TMA]],
            'group' => ['group', ['groupId' => $group]],
            default => [$change, null],
        };
        self::assertSame(200, $this->post('game', $action, $body)[0]);

        self::assertSame(['<game>'], $this->outbox());
        self::assertFalse($this->state('game')['sync']);
        self::assertSame([], $this->runQueuedTasks());
    }

    #[Test]
    public function a_refused_change_queues_nothing(): void {
        $this->arrange(['game' => self::SOLO_EVO5]);
        $this->switchOutboxOn();

        self::assertSame(400, $this->post('game', 'changeMode', ['mode' => self::TEAM_DEATHMATCH])[0]);

        self::assertSame([], $this->outbox());
        self::assertTrue($this->state('game')['sync']);
    }
}
