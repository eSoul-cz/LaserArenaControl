<?php

declare(strict_types=1);

namespace App\Cli\Commands\Modes;

use App\Modes\ArenaModes;
use App\Modes\ConsoleStyles;
use App\Modes\ReleaseStyles;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * The styles a console should hold and what waits to be written.
 */
class StylesCommand extends Command
{
    use EvoSixSystem;

    public function __construct(private readonly ArenaModes $modes, private readonly ConsoleStyles $styles) {
        parent::__construct('modes:styles');
    }

    public static function getDefaultName(): ?string {
        return 'modes:styles';
    }

    public static function getDefaultDescription(): ?string {
        return 'List the styles the console should hold and what differs from what LAC last wrote.';
    }

    protected function configure(): void {
        $this->addOption('system', null, InputOption::VALUE_REQUIRED, 'The system of the console');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        $system = self::system($input);
        try {
            $changes = $this->styles->changes($system);
            $wanted = $this->styles->wanted($system);
        } catch (RuntimeException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');
            return self::FAILURE;
        }
        $state = array_fill_keys($changes['add'], 'new') + array_fill_keys($changes['change'], 'changed');
        foreach ($wanted as $style) {
            $output->writeln(sprintf('  %-40s %s', $style['title'], $state[$style['title']] ?? 'written'), OutputInterface::OUTPUT_RAW);
        }
        foreach ($changes['remove'] as $title) {
            $output->writeln(sprintf('  %-40s %s', $title, 'to remove'), OutputInterface::OUTPUT_RAW);
        }
        foreach (ReleaseStyles::of($this->modes->all(), $this->modes->layout())['skipped'] as $style => $reason) {
            $output->writeln('Not on this console: ' . $style . ': ' . $reason, OutputInterface::OUTPUT_RAW);
        }

        return self::SUCCESS;
    }
}
