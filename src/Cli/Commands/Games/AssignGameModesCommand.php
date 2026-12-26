<?php

declare(strict_types=1);

namespace App\Cli\Commands\Games;

use App\CQRS\Commands\ChangeStoredGameModeCommand;
use App\CQRS\Queries\GameModes\FindModeByNameQuery;
use App\DataObjects\Db\Games\MinimalGameRow;
use App\Game\Application\UnifiedGamesSwitch;
use App\GameModels\Factory\GameFactory;
use App\GameModels\Factory\GameModeFactory;
use App\Models\SystemType;
use Lsr\CQRS\CommandBus;
use Lsr\Db\Connection;
use Lsr\Lg\Results\Enums\GameModeType;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class AssignGameModesCommand extends Command
{
    public function __construct(
        private readonly UnifiedGamesSwitch $unified,
        private readonly Connection         $db,
        private readonly CommandBus         $commands,
    ) {
        parent::__construct('games:game-modes');
    }

    public static function getDefaultName(): ?string {
        return 'games:game-modes';
    }

    public static function getDefaultDescription(): ?string {
        return 'Assign game modes to empty games.';
    }

    protected function configure(): void {
        $this->addArgument('offset', InputArgument::OPTIONAL, 'Games DB offset', 0);
        $this->addArgument('limit', InputArgument::OPTIONAL, 'Games DB limit', 200);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        $limit = (int) $input->getArgument('limit');
        $offset = (int) $input->getArgument('offset');

        if ($this->unified->enabled) {
            return $this->assignStored($output, $limit, $offset);
        }

        $query = GameFactory::queryGames(true)
            ->where('id_mode IS NULL')
            ->orderBy('start')
            ->desc()
            ->limit($limit)
            ->offset($offset);


        $games = $query->fetchIteratorDto(MinimalGameRow::class);

        $count = 0;
        foreach ($games as $row) {
            $game = GameFactory::getByCode($row->code);
            if ( ! isset($game)) {
                continue;
            }
            /** @var value-of<SystemType> $gameSystem */
            $gameSystem = $game::SYSTEM;
            $query = new FindModeByNameQuery()
                ->consoleName($game->modeName)
                ->type($game->gameType)
                ->systems($gameSystem);
            $mode = $query->get();
            $game->mode = GameModeFactory::find($game->modeName, $game->gameType, $gameSystem);
            $output->writeln(
                'Game: '
                . $game->code . ' '
                . $gameSystem . ' '
                . str_pad($game->modeName, 16) . ' (' . $game->gameType->value . ') '
                . str_pad($game->mode->name, 20) . ' '
                . ' DB: ' . str_pad(
                    (
                        $mode === null ?
                        'not found'
                        : str_pad((string)$mode->id_mode, 2) . ' ' . $mode->name
                    ),
                    22,
                )
                . ' Class: ' . str_pad((string)($game->mode->id ?? 'NULL'), 4) . ' '
                . $game->mode::class,
            );
            if ( ! $game->save()) {
                $output->writeln('<error>Failed to save game into DB</error>');
            } else {
                $count++;
            }
            unset($game);
        }

        $output->writeln('<info>Done - ' . $count . ' games</info>');
        return self::SUCCESS;
    }

    /**
     * The finished games of the unified tables without a mode number get the mode their title names.
     */
    private function assignStored(OutputInterface $output, int $limit, int $offset): int {
        $rows = $this->db->query(
            'SELECT [g].[code], [g].[mode_name], [g].[game_type], [g].[system] FROM [games] [g]
             LEFT JOIN [game_legacy_modes] [m] ON [m].[game_id] = [g].[id]
             WHERE [m].[game_id] IS NULL AND [g].[end] IS NOT NULL ORDER BY [g].[start] DESC LIMIT %i OFFSET %i',
            $limit,
            $offset,
        )->fetchAll();

        $count = 0;
        foreach ($rows as $row) {
            $mode = GameModeFactory::find((string) $row->mode_name, GameModeType::from((string) $row->game_type), (string) $row->system);
            $output->writeln('Game: ' . $row->code . ' ' . $row->system . ' ' . $row->mode_name . ' ' . $mode->name);
            if ($mode->id === null) {
                continue;
            }
            $edit = $this->commands->dispatch(new ChangeStoredGameModeCommand((string) $row->code, $mode->id, nameOnly: true));
            if ($edit->success) {
                ++$count;
            } else {
                $output->writeln('<error>' . $edit->message . '</error>');
            }
        }
        $output->writeln('<info>Done - ' . $count . ' games</info>');

        return self::SUCCESS;
    }
}
