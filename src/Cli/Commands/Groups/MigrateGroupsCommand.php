<?php

declare(strict_types=1);

namespace App\Cli\Commands\Groups;

use App\Game\Application\Cutover\CutoverState;
use App\Game\Application\UnifiedGamesSwitch;
use App\Groups\Application\GroupAdoption;
use App\Groups\Application\GroupChanges;
use App\Groups\Infrastructure\GroupMirror;
use App\Groups\Infrastructure\GroupRepository;
use Override;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Takes the old groups over into session groups, with the same ids: the ones with games, except the groups of tables and
 * tournaments. Can be run again: what was taken over is left alone.
 */
class MigrateGroupsCommand extends Command
{
    public function __construct(
        private readonly UnifiedGamesSwitch $unified,
        private readonly CutoverState       $cutover,
        private readonly GroupRepository    $repository,
        private readonly GroupAdoption      $adoption,
        private readonly GroupChanges       $changes,
        private readonly GroupMirror        $mirror,
    ) {
        parent::__construct();
    }

    public static function getDefaultName(): ?string {
        return 'groups:migrate';
    }

    public static function getDefaultDescription(): ?string {
        return 'Take the old groups with games over into session groups.';
    }

    #[Override]
    protected function execute(InputInterface $input, OutputInterface $output): int {
        if ( ! $this->unified->enabled) {
            $output->writeln('<error>Session groups need the unified game tables: turn LAC_UNIFIED_GAMES on first.</error>');
            return self::FAILURE;
        }
        $this->cutover->assertVerified();

        $skip = array_flip($this->repository->heldGroups());
        $ids = $this->repository->ids();
        $games = $this->repository->groupGames($ids);
        $taken = 0;
        $failed = 0;
        foreach ($ids as $id) {
            if (isset($skip[$id]) || ! isset($games[$id])) {
                continue;
            }
            try {
                $group = $this->repository->find($id);
                if ($group === null || $group->adopted) {
                    continue;
                }
                $this->changes->transaction(fn () => $this->adoption->adopt($group));
                $this->mirror->forget($id);
                $taken++;
                $output->writeln(sprintf('%d: %s', $id, $group->name), OutputInterface::VERBOSITY_VERBOSE);
            } catch (Throwable $e) {
                $failed++;
                $output->writeln(sprintf('<error>Group %d was not taken over: %s</error>', $id, $e->getMessage()));
            }
        }
        $output->writeln(sprintf('Taken over %d groups, %d failed.', $taken, $failed));

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
