<?php

declare(strict_types=1);

namespace Tests\Support\Agent;

use App\Agent\Live\LiveEvent;
use App\Agent\Live\LiveHistory;
use DateTimeImmutable;

/**
 * The kept events of games, as a test says they are.
 */
final class InMemoryLiveHistory implements LiveHistory
{
    /** @var list<array{string, LiveEvent}> Run and event, in the order kept */
    public array $kept = [];

    public function keep(string $run, LiveEvent ...$events): void {
        foreach ($events as $event) {
            $this->kept[] = [$run, $event];
        }
    }

    public function ofGame(int $systemId, string $run, int $gameSeq, int $beforeSeq): array {
        return array_values(array_map(
            static fn (array $row): LiveEvent => $row[1],
            array_filter($this->kept, static fn (array $row): bool => $row[0] === $run && $row[1]->gameSeq === $gameSeq && $row[1]->seq < $beforeSeq),
        ));
    }

    public function ofOtherRuns(int $systemId, string $run, string $file, DateTimeImmutable $start): array {
        $name = pathinfo($file, PATHINFO_FILENAME);
        return array_values(array_map(
            static fn (array $row): LiveEvent => $row[1],
            array_filter($this->kept, static fn (array $row): bool => $row[0] !== $run && pathinfo((string) $row[1]->game, PATHINFO_FILENAME) === $name),
        ));
    }
}
