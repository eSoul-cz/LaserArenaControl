<?php

declare(strict_types=1);

namespace App\Cli\Commands\Tournament;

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
                matches, which replaces a total typed on the results page.

                Rounds that were already drawn are never changed. Those the wrong points filled are listed: whether to
                draw or play them again is for the organiser to decide.

                A draw typed by hand over different scores cannot be told apart from the fault in the legacy game
                tables: read the list before --write, and leave out a tournament with --tournament on the others.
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
            ($this->readOnly)(fn () => $this->report($this->recount->find($id), $output));
            $output->writeln('Nothing was stored. Run with --write to store the right points.');
            return self::SUCCESS;
        }

        $found = $this->recount->find($id);
        $this->report($found, $output);
        $this->recount->write($found);
        $output->writeln('The right points are stored.');

        return self::SUCCESS;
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
    }

    /** @param array<string> $names */
    private static function names(array $names): string {
        return OutputFormatter::escape(implode(', ', $names));
    }
}
