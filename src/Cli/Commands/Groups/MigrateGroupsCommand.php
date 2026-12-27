<?php

declare(strict_types=1);

namespace App\Cli\Commands\Groups;

use App\Game\Application\Cutover\CutoverState;
use App\Groups\Application\GroupTakeover;
use App\Groups\Application\SessionGroupsSwitch;
use Override;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Takes the old groups over into session groups ({@see GroupTakeover}), on an arena that runs the unified tables already.
 */
class MigrateGroupsCommand extends Command
{
    public function __construct(
        private readonly SessionGroupsSwitch $sessionGroups,
        private readonly CutoverState        $cutover,
        private readonly GroupTakeover       $takeover,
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

        [$taken, $failed] = $this->takeover->all(
            static function (int $id, string $name, ?Throwable $e) use ($output): void {
                if ($e === null) {
                    $output->writeln(sprintf('%d: %s', $id, $name), OutputInterface::VERBOSITY_VERBOSE);
                } else {
                    $output->writeln(sprintf('<error>Group %d was not taken over: %s</error>', $id, $e->getMessage()));
                }
            },
        );
        $output->writeln(sprintf('Taken over %d groups, %d failed.', count($taken), $failed));

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
