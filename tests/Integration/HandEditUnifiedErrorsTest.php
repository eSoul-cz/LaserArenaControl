<?php

declare(strict_types=1);

namespace Tests\Integration;

use Generator;
use Lsr\Db\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\HandEdits\EditsStoredGames;

/**
 * {@see HandEditErrorsTest} with the switch to the unified game tables on: every refusal says why, and nothing changes.
 */
final class HandEditUnifiedErrorsTest extends TestCase
{
    use EditsStoredGames;

    /** @return Generator<string, array{string, array<string, mixed>|null}> */
    public static function edits(): Generator {
        yield 'change of the mode' => ['changeMode', ['mode' => self::DEATHMATCH]];
        yield 'recalculation of scores' => ['recalcScores', null];
        yield 'recalculation of skill' => ['recalcSkill', null];
        yield 'change of the group' => ['group', ['groupId' => 0]];
    }

    /** @param array<string, mixed>|null $body */
    #[Test]
    #[DataProvider('edits')]
    public function an_unknown_game_is_not_found(string $action, ?array $body): void {
        $this->arrange(['game' => self::TEAM_EVO5]);
        $before = $this->state('game');

        [$status, $answer] = $this->postCode('gunknown', $action, $body);

        self::assertSame([404, 'Game not found'], [$status, $answer['title']]);
        self::assertSame([], $this->runQueuedTasks());
        self::assertSame($before, $this->state('game'));
    }

    /** @return Generator<string, array{string, array<string, mixed>|null, int, string}> */
    public static function refused(): Generator {
        yield 'no body' => ['changeMode', null, 400, 'Invalid game mode ID'];
        yield 'no mode' => ['changeMode', [], 400, 'Invalid game mode ID'];
        yield 'mode zero' => ['changeMode', ['mode' => 0], 400, 'Invalid game mode ID'];
        yield 'negative mode' => ['changeMode', ['mode' => -1], 400, 'Invalid game mode ID'];
        yield 'mode as a word' => ['changeMode', ['mode' => 'solo'], 400, 'Invalid game mode ID'];
        yield 'unknown mode' => ['changeMode', ['mode' => 999999], 404, 'Game mode not found'];
        yield 'mode of another system' => ['changeMode', ['mode' => 9102], 400, 'Given game mode does not support the game\'s system (evo5)'];
        yield 'group as a word' => ['group', ['groupId' => 'none'], 400, 'Invalid group ID'];
        yield 'negative group' => ['group', ['groupId' => -3], 400, 'Invalid group ID'];
        yield 'unknown group' => ['group', ['groupId' => 999999], 404, 'Group not found'];
    }

    /** @param array<string, mixed>|null $body */
    #[Test]
    #[DataProvider('refused')]
    public function a_refused_change_says_why_and_changes_nothing(string $action, ?array $body, int $status, string $why): void {
        $this->addMode(9102, 'Hand edit EVO-6 only', 'evo6');
        $this->arrange(['game' => self::TEAM_EVO5]);
        $before = $this->state('game');
        $mode = $this->storedMode();
        $this->cachePrint('game');

        [$answered, $answer] = $this->post('game', $action, $body);

        self::assertSame([$status, $why], [$answered, $answer['title']]);
        self::assertSame([], $this->runQueuedTasks());
        self::assertSame($before, $this->state('game'));
        self::assertSame($mode, $this->storedMode());
        self::assertSame(2, $this->cachedPrints());
        $this->assertNoEvents();
    }

    #[Test]
    public function a_game_without_teams_is_made_solo_or_takes_another_team_mode(): void {
        $this->arrange(['game' => self::TEAM_EVO5]);
        $game = $this->row('game')->id;
        DB::update('game_players', ['team_id' => null], ['[game_id] = %i', $game]);
        DB::delete('game_teams', ['[game_id] = %i', $game]);
        $before = $this->state('game');

        self::assertSame(200, $this->post('game', 'changeMode', ['mode' => self::TMA])[0]);
        $tma = $this->state('game');
        self::assertSame(self::TMA, $tma['mode']['id']);
        self::assertSame(self::column($before, 'score'), self::column($tma, 'score'));

        self::assertSame(200, $this->post('game', 'changeMode', ['mode' => self::DEATHMATCH])[0]);
        self::assertSame('SOLO', $this->state('game')['gameType']);
    }

    private function storedMode(): ?int {
        $mode = DB::select('game_legacy_modes', '[mode_id]')->where('[game_id] = %i', $this->row('game')->id)->fetchSingle(false);
        return $mode === null ? null : (int) $mode;
    }
}
