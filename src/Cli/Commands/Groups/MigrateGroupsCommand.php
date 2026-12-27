<?php

declare(strict_types=1);

namespace App\Cli\Commands\Groups;

use App\Game\Application\Cutover\CutoverState;
use App\Groups\Application\GroupChanges;
use App\Groups\Application\SessionGroupsSwitch;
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
        private readonly SessionGroupsSwitch $sessionGroups,
        private readonly CutoverState        $cutover,
        private readonly GroupRepository     $repository,
        private readonly GroupChanges        $changes,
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
        // While the old drawer is in use it goes on counting paid games, which a group taken over would not see
        if ( ! $this->sessionGroups->enabled) {
            $output->writeln('<error>Turn LAC_SESSION_GROUPS on first (with LAC_UNIFIED_GAMES) and restart the application.</error>');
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
                $this->changes->adopt($group);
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
