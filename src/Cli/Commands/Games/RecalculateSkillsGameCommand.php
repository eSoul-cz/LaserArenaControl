<?php

declare(strict_types=1);

namespace App\Cli\Commands\Games;

use App\Cli\Colors;
use App\Cli\Enums\ForegroundColors;
use App\CQRS\Commands\RecalculateStoredSkillCommand;
use App\Game\Application\Cutover\CutoverState;
use App\Game\Application\Query\GameFilter;
use App\Game\Application\Query\GameIndex;
use App\Game\Application\Query\GameSort;
use App\Game\Application\UnifiedGamesSwitch;
use App\GameModels\Factory\GameFactory;
use App\Services\GameSaver;
use Lsr\CQRS\CommandBus;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class RecalculateSkillsGameCommand extends Command
{
    public function __construct(
        private readonly UnifiedGamesSwitch $unifiedGames,
        private readonly GameIndex          $games,
        private readonly CommandBus         $commands,
        private readonly CutoverState       $cutover,
    ) {
        parent::__construct('regression:skills');
    }

    public static function getDefaultName(): ?string {
        return 'regression:skills';
    }

    public static function getDefaultDescription(): ?string {
        return 'Recalculate game skills.';
    }

    protected function configure(): void {
        $this->addArgument('offset', InputArgument::OPTIONAL, 'Games DB offset', 0);
        $this->addArgument('limit', InputArgument::OPTIONAL, 'Games DB limit', 200);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        $limit = (int) $input->getArgument('limit');
        $offset = (int) $input->getArgument('offset');

        if ($this->unifiedGames->enabled) {
            $this->cutover->assertVerified();
            return $this->recalculateStored($output, max(0, $limit), max(0, $offset));
        }

        $games = GameFactory::queryGames(true)
            ->orderBy('start')
            ->desc()
            ->offset($offset)
            ->limit($limit)
            ->fetchIterator();

        foreach ($games as $row) {
            $game = GameFactory::getByCode($row->code);
            if ( ! isset($game)) {
                continue;
            }
            assert($game->isFinished());
            $output->writeln(sprintf('Calculating game %s (%s)', $game->start->format('d.m.Y H:i'), $game->code));
            $game->calculateSkills();
            if ( ! GameSaver::save($game)) {
                $output->writeln(
                    Colors::color(ForegroundColors::RED) . 'Failed to save game into DB' . Colors::reset(),
                );
            }
            unset($game);
        }

        $output->writeln(
            Colors::color(ForegroundColors::GREEN) . 'Done' . Colors::reset(),
        );
        return self::SUCCESS;
    }

    /**
     * The games of the unified tables, each through the change a recalculation by hand makes. A game whose skill stays
     * is left alone; a changed one is sent by the next synchronisation.
     *
     * @param int<0,max> $limit
     * @param int<0,max> $offset
     */
    private function recalculateStored(OutputInterface $output, int $limit, int $offset): int {
        $result = self::SUCCESS;
        foreach ($this->games->rows(new GameFilter(finished: true), GameSort::Start, true, $limit, $offset) as $row) {
            $output->writeln(sprintf('Calculating game %s (%s)', $row->start->format('d.m.Y H:i'), $row->code));
            $edit = $this->commands->dispatch(new RecalculateStoredSkillCommand($row->code, always: false));
            if ( ! $edit->success) {
                $output->writeln(Colors::color(ForegroundColors::RED) . $edit->message . Colors::reset());
                $result = self::FAILURE;
            }
        }
        $output->writeln(Colors::color(ForegroundColors::GREEN) . 'Done' . Colors::reset());

        return $result;
    }
}
