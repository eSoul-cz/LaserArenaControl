<?php

declare(strict_types=1);

namespace Tests\Unit\Groups;

use App\Groups\Domain\Owed;
use App\Groups\Domain\PaymentAccount;
use App\Groups\Domain\PaymentCell;
use App\Groups\Domain\PaymentChange;
use App\Groups\Domain\PaymentRow;
use App\Groups\Domain\Payments;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;

class PaymentsTest extends TestCase
{
    /**
     * The account after a change, as the database would hold it: a removed row has to be there, one game is never paid
     * twice by one person.
     */
    private static function apply(PaymentAccount $account, PaymentChange $change): PaymentAccount {
        $rows = $account->payments;
        foreach ($change->remove as $row) {
            if ($row->personId !== $account->personId) {
                continue;
            }
            $at = array_search($row->code, $rows, true);
            self::assertNotFalse($at, 'Removes a row that is not there.');
            array_splice($rows, $at, 1);
        }
        foreach ($change->add as $row) {
            if ($row->personId !== $account->personId) {
                continue;
            }
            if ($row->code !== null) {
                self::assertNotContains($row->code, $rows, 'Pays a game twice.');
            }
            $rows[] = $row->code;
        }
        return new PaymentAccount($account->personId, $account->finished, $account->running, $rows, $account->free);
    }

    public function test_prepaid_games_pay_the_oldest_ones(): void {
        $standing = Owed::of(new PaymentAccount(1, ['a', 'b', 'c', 'd'], payments: ['b', null, null]));

        self::assertSame(['a', 'b', 'c'], $standing->paid);
        self::assertSame(['d'], $standing->owed);
        self::assertSame(0, $standing->prepaid);
    }

    public function test_what_is_not_played_yet_stays_prepaid_and_covers_a_running_game(): void {
        $standing = Owed::of(new PaymentAccount(1, ['a'], ['r'], [null, null, null]));

        self::assertSame(['a', 'r'], $standing->paid);
        self::assertSame([], $standing->owed);
        self::assertSame(1, $standing->prepaid);
    }

    public function test_a_running_game_is_not_owed_but_can_be_paid(): void {
        $standing = Owed::of(new PaymentAccount(1, ['a'], ['r'], ['r']));

        self::assertSame(['r'], $standing->paid);
        self::assertSame(['a'], $standing->owed);
        self::assertSame(0, $standing->prepaid);
    }

    public function test_a_payment_of_a_game_the_person_did_not_play_is_prepaid(): void {
        // The result was given to somebody else afterwards: the money stays with who paid.
        $standing = Owed::of(new PaymentAccount(1, ['b', 'c'], payments: ['a']));

        self::assertSame(['b'], $standing->paid);
        self::assertSame(['c'], $standing->owed);
    }

    public function test_a_free_person_never_owes(): void {
        $account = new PaymentAccount(1, ['a', 'b'], payments: [null], free: true);

        self::assertSame([], Owed::of($account)->owed);
        self::assertSame(1, Owed::of($account)->prepaid);
        self::assertTrue(Payments::person($account)->isEmpty());
        self::assertTrue(Payments::game([$account], 'a')->isEmpty());
        self::assertTrue(Payments::everybody([$account], 5)->isEmpty());
    }

    public function test_boxes(): void {
        $accounts = [
            1 => new PaymentAccount(1, ['a', 'b'], payments: ['a']),
            2 => new PaymentAccount(2, ['a', 'b']),
        ];

        $change = Payments::cells($accounts, [new PaymentCell(1, 'a', false), new PaymentCell(2, 'b', true)]);

        self::assertEquals([new PaymentRow(2, 'b')], $change->add);
        self::assertEquals([new PaymentRow(1, 'a')], $change->remove);
    }

    public function test_a_box_as_it_is_already_changes_nothing(): void {
        $accounts = [1 => new PaymentAccount(1, ['a', 'b'], payments: [null])];

        $change = Payments::cells($accounts, [new PaymentCell(1, 'a', true), new PaymentCell(1, 'b', false)]);

        self::assertTrue($change->isEmpty());
    }

    public function test_unticking_a_game_a_prepaid_one_paid_keeps_the_other_games_paid(): void {
        $account = new PaymentAccount(1, ['a', 'b', 'c'], payments: [null, null]);

        $after = self::apply($account, Payments::cells([1 => $account], [new PaymentCell(1, 'a', false)]));

        self::assertSame(['b'], Owed::of($after)->paid);
        self::assertSame(['a', 'c'], Owed::of($after)->owed);
        self::assertSame(0, Owed::of($after)->prepaid);
    }

    public function test_unticking_one_game_leaves_the_others_as_they_were(): void {
        // "a" has its own row, the prepaid game paid "b": without "a" it would move there and leave "b" owed.
        $account = new PaymentAccount(1, ['a', 'b'], payments: ['a', null]);

        $change = Payments::cells([1 => $account], [new PaymentCell(1, 'a', false)]);
        $after = self::apply($account, $change);

        self::assertSame(['b'], Owed::of($after)->paid);
        self::assertSame(['a'], Owed::of($after)->owed);
        self::assertEqualsCanonicalizing($account->payments, self::apply($after, $change->inverse())->payments);
    }

    public function test_unticking_takes_the_unused_prepaid_games_too(): void {
        // Otherwise one of them would pay the game again at once and the box would stay ticked.
        $account = new PaymentAccount(1, ['a'], payments: ['a', null, null]);

        $change = Payments::cells([1 => $account], [new PaymentCell(1, 'a', false)]);
        $after = self::apply($account, $change);

        self::assertSame(['a'], Owed::of($after)->owed);
        self::assertSame(0, Owed::of($after)->prepaid);
        self::assertEqualsCanonicalizing($account->payments, self::apply($after, $change->inverse())->payments);
    }

    public function test_a_box_of_a_game_not_played_is_refused(): void {
        $this->expectException(InvalidArgumentException::class);

        Payments::cells([1 => new PaymentAccount(1, ['a'])], [new PaymentCell(1, 'x', true)]);
    }

    public function test_a_box_of_somebody_else_is_refused(): void {
        $this->expectException(InvalidArgumentException::class);

        Payments::cells([1 => new PaymentAccount(1, ['a'])], [new PaymentCell(2, 'a', true)]);
    }

    public function test_a_whole_person_pays_what_is_owed(): void {
        $account = new PaymentAccount(1, ['a', 'b', 'c'], ['r'], ['b']);

        $change = Payments::person($account);

        self::assertEquals([new PaymentRow(1, 'a'), new PaymentRow(1, 'c')], $change->add);
        self::assertSame([], $change->remove);
    }

    public function test_a_whole_game(): void {
        $accounts = [
            new PaymentAccount(1, ['a']),
            new PaymentAccount(2, ['a'], payments: ['a']),
            new PaymentAccount(3, ['a'], payments: [null]),
            new PaymentAccount(4, ['b']),
            new PaymentAccount(5, ['a'], free: true),
            new PaymentAccount(6, running: ['a']),
        ];

        self::assertEquals(
            [new PaymentRow(1, 'a'), new PaymentRow(6, 'a')],
            Payments::game($accounts, 'a')->add,
        );
    }

    public function test_games_for_everybody_top_up_once(): void {
        $played = new PaymentAccount(1, ['a', 'b'], payments: ['b']);
        $fresh = new PaymentAccount(2);
        $paid = new PaymentAccount(3, ['a'], payments: [null, null, null, null]);

        $change = Payments::everybody([$played, $fresh, $paid], 3);

        self::assertEquals(
            [new PaymentRow(1, 'a'), new PaymentRow(1, null), new PaymentRow(2, null), new PaymentRow(2, null), new PaymentRow(2, null)],
            $change->add,
        );
        self::assertTrue(Payments::everybody([self::apply($played, $change), self::apply($fresh, $change)], 3)->isEmpty());
    }

    public function test_no_games_for_everybody_is_refused(): void {
        $this->expectException(InvalidArgumentException::class);

        Payments::everybody([], 0);
    }

    public function test_any_clicks_can_be_taken_back(): void {
        for ($seed = 0; $seed < 300; $seed++) {
            $random = new Randomizer(new Mt19937($seed));
            $finished = array_slice(['a', 'b', 'c'], 0, $random->getInt(1, 3));
            $running = ['r'];
            $account = new PaymentAccount(1, $finished, $running);
            $changes = [];
            for ($click = 0; $click < 16; $click++) {
                // Games finish and start between the clicks.
                if ($random->getInt(0, 3) === 0) {
                    $finished = [...$finished, ...$running];
                    $running = ["g{$click}"];
                    $account = new PaymentAccount(1, $finished, $running, $account->payments);
                }
                $own = [...$finished, ...$running];
                $code = $own[$random->getInt(0, count($own) - 1)];
                $paid = $random->getInt(0, 1) === 1;
                $kind = $random->getInt(0, 3);
                $change = match ($kind) {
                    0 => Payments::cells([1 => $account], [new PaymentCell(1, $code, $paid)]),
                    1 => Payments::person($account),
                    2 => Payments::game([$account], $code),
                    default => Payments::everybody([$account], $random->getInt(1, 6)),
                };
                $before = Owed::of($account)->paid;
                $account = self::apply($account, $change);
                $changes[] = $change;

                $standing = Owed::of($account);
                self::assertFalse($standing->prepaid > 0 && $standing->owed !== [], "seed {$seed}");
                if ($kind === 0) {
                    // The clicked box is as asked, every other one as it was.
                    $expected = $paid ? array_unique([...$before, $code]) : array_diff($before, [$code]);
                    $now = $standing->paid;
                    sort($expected);
                    sort($now);
                    self::assertSame($expected, $now, "seed {$seed}, {$click}");
                } else {
                    self::assertSame([], array_diff($before, $standing->paid), "seed {$seed}, {$click}");
                }
            }
            foreach (array_reverse($changes) as $change) {
                $account = self::apply($account, $change->inverse());
            }

            self::assertSame([], $account->payments, "seed {$seed}");
        }
    }
}
