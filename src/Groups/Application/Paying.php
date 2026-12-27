<?php

declare(strict_types=1);

namespace App\Groups\Application;

use App\Groups\Domain\PaymentAccount;
use App\Groups\Domain\PaymentCell;
use App\Groups\Domain\PaymentChange;
use App\Groups\Domain\PaymentRow;
use App\Groups\Domain\Payments;
use App\Groups\Infrastructure\GroupRepository;
use InvalidArgumentException;
use JsonException;

/**
 * Marking games as paid. A click answers with what takes it back; nothing of it is kept on the server. Every method
 * writes, inside {@see GroupChanges::change()}.
 */
final readonly class Paying
{
    public function __construct(
        private GroupRepository $repository,
        private GroupDetails    $details,
    ) {
    }

    /**
     * @param list<PaymentCell> $cells
     *
     * @return string What takes the change back
     */
    public function cells(int $groupId, array $cells): string {
        return $this->apply($groupId, static fn (array $accounts) => Payments::cells($accounts, $cells));
    }

    /** Everything the person owes */
    public function person(int $groupId, int $personId): string {
        return $this->apply(
            $groupId,
            static fn (array $accounts) => Payments::person($accounts[$personId] ?? throw GroupError::notFound()),
        );
    }

    /** A whole game */
    public function game(int $groupId, string $code): string {
        return $this->apply($groupId, static fn (array $accounts) => Payments::game($accounts, $code));
    }

    /** So many games for everybody */
    public function everybody(int $groupId, int $games): string {
        return $this->apply($groupId, static fn (array $accounts) => Payments::everybody($accounts, $games));
    }

    public function undo(int $groupId, string $undo): void {
        [$change, $left] = self::decode($undo);
        $members = $this->repository->memberGroups(
            array_map(static fn (PaymentRow $row) => $row->personId, [...$change->add, ...$change->remove]),
        );
        foreach ([...$change->add, ...$change->remove] as $row) {
            if (($members[$row->personId] ?? null) !== $groupId) {
                throw self::invalid();
            }
        }
        // Only what is still as the click left it: the same request sent twice, or a box changed since, is not taken
        // back again. Games paid ahead have no code to tell them apart by.
        $now = $this->counts($change);
        $untouched = static fn (PaymentRow $row) => ($now[self::key($row)] ?? 0) === ($left[self::key($row)] ?? 0);
        $this->write(
            new PaymentChange(
                array_values(array_filter($change->add, $untouched)),
                array_values(array_filter($change->remove, $untouched)),
            ),
        );
    }

    /**
     * @param callable(array<int,PaymentAccount>): PaymentChange $decide
     */
    private function apply(int $groupId, callable $decide): string {
        try {
            $change = $decide($this->accounts($groupId));
        } catch (InvalidArgumentException) {
            throw self::invalid();
        }
        $change = new PaymentChange(self::stored($change->add), self::stored($change->remove));
        $this->write($change);
        $back = $change->inverse();

        return base64_encode(
            json_encode(
                [
                    'add'    => array_map(static fn (PaymentRow $row) => [$row->personId, $row->code], $back->add),
                    'remove' => array_map(static fn (PaymentRow $row) => [$row->personId, $row->code], $back->remove),
                    'left'   => $this->counts($back),
                ],
                JSON_THROW_ON_ERROR,
            ),
        );
    }

    /**
     * @return array<string,int> The stored rows of each person and game the change names, by {@see self::key()}
     */
    private function counts(PaymentChange $change): array {
        $rows = [...$change->add, ...$change->remove];
        $payments = $this->repository->payments(
            array_values(array_unique(array_map(static fn (PaymentRow $row) => $row->personId, $rows))),
        );
        $counts = [];
        foreach ($rows as $row) {
            $counts[self::key($row)] = count(array_keys($payments[$row->personId] ?? [], $row->code, true));
        }

        return $counts;
    }

    private static function key(PaymentRow $row): string {
        return $row->personId . ':' . $row->code;
    }

    /**
     * @return array<int,PaymentAccount> By person
     */
    private function accounts(int $groupId): array {
        $members = $this->repository->members([$groupId]);
        $ids = array_map(static fn ($member) => $member->id, $members);
        $games = $this->repository->memberGames($ids);
        $payments = $this->repository->payments($ids);
        $running = [];
        foreach ($this->details->currentGames() as $current) {
            foreach ($current['vests'] as $personId) {
                $running[$personId][] = $current['game']->code;
            }
        }
        $accounts = [];
        foreach ($members as $member) {
            $accounts[$member->id] = new PaymentAccount(
                $member->id,
                array_column($games[$member->id] ?? [], 'code'),
                $running[$member->id] ?? [],
                $payments[$member->id] ?? [],
                $member->free,
            );
        }

        return $accounts;
    }

    /**
     * A loaded or playing game has no code of its own yet (`<system>-loaded`, `<system>-playing`), so it is never
     * stored: paying it is a game paid ahead, which pays the finished game by itself.
     *
     * @param list<PaymentRow> $rows
     *
     * @return list<PaymentRow>
     */
    private static function stored(array $rows): array {
        return array_map(
            static fn (PaymentRow $row) => $row->code !== null && preg_match('/-(loaded|playing)$/', $row->code) === 1
                ? new PaymentRow($row->personId, null)
                : $row,
            $rows,
        );
    }

    private function write(PaymentChange $change): void {
        foreach ($change->remove as $row) {
            $this->repository->removePayment($row->personId, $row->code);
        }
        foreach ($change->add as $row) {
            $this->repository->addPayment($row->personId, $row->code);
        }
    }

    /**
     * @return array{PaymentChange,array<array-key,mixed>} What to do, and the rows as they were when it was made
     */
    private static function decode(string $undo): array {
        try {
            $data = json_decode((string) base64_decode($undo, true), true, 4, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw self::invalid();
        }
        $rows = [];
        foreach (['add', 'remove'] as $key) {
            $rows[$key] = [];
            foreach (is_array($data) && is_array($data[$key] ?? null) ? $data[$key] : throw self::invalid() as $row) {
                if ( ! is_array($row) || ! is_int($row[0] ?? null) || ! (($row[1] ?? null) === null || is_string($row[1]))) {
                    throw self::invalid();
                }
                $rows[$key][] = new PaymentRow($row[0], $row[1] ?? null);
            }
        }

        $left = is_array($data['left'] ?? null) ? $data['left'] : throw self::invalid();

        return [new PaymentChange($rows['add'], $rows['remove']), $left];
    }

    private static function invalid(): GroupError {
        return GroupError::invalid(lang('Neplatné označení zaplacených her.', context: 'groups'));
    }
}
