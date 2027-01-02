<?php

declare(strict_types=1);

namespace App\Cli\Commands\Modes;

use App\Modes\ArenaModes;
use App\Modes\ConsoleExport;
use App\Modes\ConsoleStyles;
use App\Modes\ReleaseStyles;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * What a write would do to a console as an export read now shows it. It writes nothing to the console.
 */
class StylesCommand extends Command
{
    use EvoSixSystem;

    private const array REASONS = [
        'own'        => 'a style somebody made has this title',
        'tournament' => 'a tournament style',
        'partial'    => 'it could not be put back, the reading holds only part of it',
        'changed'    => 'it changed since the decision about it',
        'media'      => 'no mode gives it any more, but it has music or effects LAC did not set',
    ];

    public function __construct(private readonly ArenaModes $modes, private readonly ConsoleStyles $styles) {
        parent::__construct('modes:styles');
    }

    public static function getDefaultName(): ?string {
        return 'modes:styles';
    }

    public static function getDefaultDescription(): ?string {
        return 'List what a write would do to the console\'s styles, as an export read now shows them.';
    }

    protected function configure(): void {
        $this->addArgument('export', InputArgument::REQUIRED, 'An export of the console\'s styles; nothing of it is kept');
        $this->addOption('system', null, InputOption::VALUE_REQUIRED, 'The system of the console');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        $system = self::system($input);
        /** @var string $file */
        $file = $input->getArgument('export');
        try {
            $plan = $this->styles->preview($system, ConsoleExport::fromFile($file));
        } catch (RuntimeException | InvalidArgumentException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');
            return self::FAILURE;
        }
        $state = array_fill_keys($plan->add, 'new') + array_fill_keys($plan->change, 'changed');
        foreach ($plan->styles as $style) {
            $output->writeln(sprintf('  %-40s %s', $style['title'], $state[$style['title']] ?? 'written'), OutputInterface::OUTPUT_RAW);
        }
        foreach ($plan->remove as $title) {
            $output->writeln(sprintf('  %-40s %s', $title, 'to remove'), OutputInterface::OUTPUT_RAW);
        }
        foreach ($plan->untouched as $style) {
            $output->writeln(sprintf('  %-40s left as it is: %s', $style['title'], self::REASONS[$style['reason']]), OutputInterface::OUTPUT_RAW);
        }
        foreach (ReleaseStyles::of($this->modes->all(), $this->modes->layout())['skipped'] as $style => $reason) {
            $output->writeln('Not on this console: ' . $style . ': ' . $reason, OutputInterface::OUTPUT_RAW);
        }

        return self::SUCCESS;
    }
}
