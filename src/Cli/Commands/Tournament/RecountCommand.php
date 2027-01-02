<?php

declare(strict_types=1);

namespace App\Cli\Commands\Tournament;

use App\Competition\Dto\RecountedMatch;
use App\Competition\Dto\TournamentRecount;
use App\Competition\Models\Group;
use App\Competition\Models\Team;
use App\Competition\Services\MatchRecount;
use App\Game\Infrastructure\ReadOnlyRun;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Run by hand only: never by the installer or the scheduler.
 */
class RecountCommand extends Command
{
    public function __construct(
        private readonly MatchRecount $recount,
        private readonly ReadOnlyRun  $readOnly,
    ) {
        parent::__construct();
    }

    public static function getDefaultName(): ?string {
        return 'tournament:recount';
    }

    public static function getDefaultDescription(): ?string {
        return 'Find the two-team matches stored as a draw although one team won. Without --write nothing is stored.';
    }

    protected function configure(): void {
        $this->addOption('write', null, InputOption::VALUE_NONE, 'Store the right points and count the standings again.');
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only list (what a run without --write does).');
        $this->addOption('tournament', null, InputOption::VALUE_REQUIRED, 'Only the tournament of this id.');
        $this->setHelp(
            <<<'HELP'
                A match is listed when both of its teams have the points of a draw and its game has a winner. --write
                gives the winner and the loser their points and counts the team totals of the tournament again from its
                matches, which replaces a total typed on the results page. Every match is read again first: one that
                changed since it was listed is left.

                Rounds that were already drawn are never changed. Those the wrong points filled are listed: whether to
                draw or play them again is for the organiser to decide.

                A draw typed by hand over different scores in the time of the old game tables cannot be told apart from
                the fault, also after the move to the unified tables: read the list before --write, and with
                --tournament store only the tournaments that have no such draw.

                LaserLiga keeps the old points of a public tournament until it is sent again; the command says which.
                HELP,
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        $write = (bool) $input->getOption('write');
        if ($write && $input->getOption('dry-run')) {
            $output->writeln('<error>Use --write or --dry-run, not both.</error>');
            return self::INVALID;
        }
        $id = $input->getOption('tournament');
        if ($id !== null && ( ! is_string($id) || ! ctype_digit($id))) {
            $output->writeln('<error>--tournament takes the id of a tournament.</error>');
            return self::INVALID;
        }
        $id = $id === null ? null : (int) $id;

        if ( ! $write) {
            // Listed inside the run: what the models load later is read through it too
            ($this->readOnly)(function () use ($id, $output): void {
                $found = $this->recount->find($id);
                $this->report($found, $output);
                $this->sendAgain($found, [], 'After --write, LaserLiga has the old points until you send it', $output);
            });
            $output->writeln('Nothing was stored. Run with --write to store the right points.');
            return self::SUCCESS;
        }

        $found = $this->recount->find($id);
        $this->report($found, $output);
        try {
            $changed = $this->recount->write($found);
        } catch (Throwable $e) {
            $output->writeln(sprintf('<error>Nothing was stored: %s</error>', OutputFormatter::escape($e->getMessage())));
            return self::FAILURE;
        }
        if ($changed !== []) {
            $output->writeln(sprintf(
                '<comment>Changed since listed, left as they are:</comment> matches %s. Run again to see them.',
                implode(', ', array_map(static fn (RecountedMatch $match): string => '#' . $match->match->id, $changed)),
            ));
        }
        $output->writeln('The right points are stored.');
        $this->sendAgain($found, $changed, 'LaserLiga has the old points until you send it', $output);

        return self::SUCCESS;
    }

    /**
     * The public tournaments with stored points: nothing sends a finished one to LaserLiga by itself.
     *
     * @param list<TournamentRecount> $found
     * @param list<RecountedMatch>    $left  Listed matches whose points were not stored
     */
    private function sendAgain(array $found, array $left, string $why, OutputInterface $output): void {
        $public = array_filter($found, static fn (TournamentRecount $recount): bool => $recount->tournament->idPublic !== null
            && array_any(
                $recount->matches,
                static fn (RecountedMatch $match): bool => $match->kept === null && ! in_array($match, $left, true),
            ));
        if ($public === []) {
            return;
        }
        $output->writeln($why . ' these public tournaments again, with a request to this application:');
        foreach ($public as $recount) {
            $output->writeln(sprintf(
                '  POST /api/tournament/%d/sync/games  (%s)',
                $recount->tournament->id,
                OutputFormatter::escape($recount->tournament->name),
            ));
        }
    }

    /**
     * @param list<TournamentRecount> $found
     */
    private function report(array $found, OutputInterface $output): void {
        $changed = $kept = $draws = 0;
        foreach ($found as $recount) {
            $tournament = $recount->tournament;
            $output->writeln('');
            $output->writeln(sprintf(
                '<info>Tournament #%d %s (%s)</info>',
                $tournament->id,
                OutputFormatter::escape($tournament->name),
                $tournament->start->format('Y-m-d'),
            ));

            $table = new Table($output);
            $table->setHeaders(['Match', 'Group', 'Start', 'Team', 'Score', 'Points', 'Right points', 'Left as it is']);
            foreach ($recount->matches as $match) {
                $match->kept === null ? ++$changed : ++$kept;
                foreach ($match->slots as $i => [$slot, $points]) {
                    $table->addRow([
                        $i === 0 ? $match->match->id : '',
                        $i === 0 ? OutputFormatter::escape((string) $match->match->group?->name) : '',
                        $i === 0 ? $match->match->start->format('Y-m-d H:i') : '',
                        OutputFormatter::escape((string) $slot->team?->name),
                        $slot->score,
                        $slot->points,
                        $match->kept === null ? $points : '',
                        $i === 0 ? (string) $match->kept : '',
                    ]);
                }
            }
            $table->render();

            foreach ($recount->laterDraws as $draw) {
                ++$draws;
                $output->writeln(sprintf(
                    '<comment>Drawn from wrong results:</comment> group %s (matches played: %d) got %s from %s%s',
                    OutputFormatter::escape($draw->group->name),
                    $draw->played,
                    self::names(array_map(static fn (Team $team): string => $team->name, $draw->seated)),
                    self::names(array_map(static fn (Group $group): string => $group->name, $draw->from)),
                    $draw->right === null
                        ? ', whose own teams are wrong.'
                        : '; the right results send ' . self::names(array_map(static fn (Team $team): string => $team->name, $draw->right)) . '.',
                ));
            }
        }

        $output->writeln('');
        $output->writeln(sprintf(
            'Matches with wrong points: %d, left as they are: %d, later rounds to decide about: %d.',
            $changed,
            $kept,
            $draws,
        ));
        if ($changed > 0) {
            $output->writeln(
                '<comment>A draw typed by hand over different scores in the time of the old game tables cannot be told '
                . 'apart from this fault, also after the move to the unified tables.</comment>',
            );
        }
    }

    /** @param array<string> $names */
    private static function names(array $names): string {
        return OutputFormatter::escape(implode(', ', $names));
    }
}
