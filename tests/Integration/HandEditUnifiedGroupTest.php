<?php

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\HandEdits\EditsStoredGames;

/**
 * {@see HandEditGroupTest} with the switch to the unified game tables on: a game moves at once, keeps its results and
 * skill, and one taken out of its group answers with no group.
 */
final class HandEditUnifiedGroupTest extends TestCase
{
    use EditsStoredGames;

    #[Test]
    public function a_game_put_into_a_group_is_unsent_at_once_and_keeps_its_results(): void {
        $this->arrange(['game' => self::TEAM_EVO5]);
        $before = $this->state('game');
        $group = $this->newGroup('Hand edit group');
        $this->cachePrint('game');

        self::assertSame(
            [200, ['message' => 'Group set', 'values' => ['game' => $this->world()->code('game'), 'group' => $group]]],
            $this->post('game', 'group', ['groupId' => $group]),
        );

        $after = $this->state('game');
        self::assertSame(array_replace($before, ['group' => 'Hand edit group', 'sync' => false]), $after);
        self::assertSame(0, $this->cachedPrints());
        self::assertSame(['SendStoredGame:false'], $this->runQueuedTasks());
        $this->assertNoEvents();
    }

    #[Test]
    public function a_game_moves_to_another_group_and_out_of_it_and_the_answer_names_no_group(): void {
        $this->arrange(['game' => self::TEAM_EVO6]);
        $other = $this->newGroup('Hand edit other group');
        self::assertSame(200, $this->post('game', 'group', ['groupId' => $other])[0]);
        self::assertSame('Hand edit other group', $this->state('game')['group']);
        $this->markSent('game');

        self::assertSame(
            [200, ['message' => 'Group set', 'values' => ['game' => $this->world()->code('game'), 'group' => null]]],
            $this->post('game', 'group', ['groupId' => 0]),
        );

        $out = $this->state('game');
        self::assertNull($out['group']);
        self::assertFalse($out['sync']);
    }

    #[Test]
    public function setting_the_same_group_again_changes_nothing_but_marks_the_game_unsent(): void {
        $this->arrange(['game' => self::SOLO_EVO5]);
        $group = $this->newGroup('Hand edit group');
        $this->post('game', 'group', ['groupId' => $group]);
        $once = $this->state('game');
        $this->markSent('game');

        self::assertSame(200, $this->post('game', 'group', ['groupId' => (string) $group])[0]);

        self::assertSame($once, $this->state('game'));
        self::assertSame($group, $this->row('game')->group_id);
    }
}
