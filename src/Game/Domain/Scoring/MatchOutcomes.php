<?php

declare(strict_types=1);

namespace App\Game\Domain\Scoring;

/**
 * The outcome of each team of a tournament match: the one rule of the import, the pairing and every change by hand.
 *
 * A match of three or four teams goes by places, and a team that scores as much as the one placed just above it shares
 * that place. Otherwise the mode says who won, and nobody winning is a draw. Places typed by the staff decide alone.
 */
final class MatchOutcomes
{
    /**
     * @param array<int,array{position:int,score:int}> $teams By the id of the team of the match
     * @param int|null $winner The team the mode of the game says won; null for a draw
     * @param bool $byHand Whether the places were typed by the staff
     *
     * @return array<int,MatchOutcome>
     */
    public static function of(int $teamsInGame, array $teams, ?int $winner, bool $byHand = false): array {
        $scores = array_column($teams, 'score', 'position');
        $first = $teams === [] ? 0 : min(array_column($teams, 'position'));

        $outcomes = [];
        foreach ($teams as $id => ['position' => $position, 'score' => $score]) {
            if ($teamsInGame === 3 || $teamsInGame === 4) {
                if ( ! $byHand && $position > 1 && ($scores[$position - 1] ?? null) === $score) {
                    --$position;
                }
                $outcomes[$id] = match (true) {
                    $position === 1                      => MatchOutcome::Win,
                    $position === 2                      => MatchOutcome::Second,
                    $position === 3 && $teamsInGame === 4 => MatchOutcome::Third,
                    $position === $teamsInGame           => MatchOutcome::Loss,
                    default                              => MatchOutcome::Draw,
                };
            } elseif ($byHand) {
                $outcomes[$id] = $position === $first ? MatchOutcome::Win : MatchOutcome::Loss;
            } else {
                $outcomes[$id] = match ($winner) {
                    null    => MatchOutcome::Draw,
                    $id     => MatchOutcome::Win,
                    default => MatchOutcome::Loss,
                };
            }
        }

        return $outcomes;
    }
}
