<?php

declare(strict_types=1);

namespace App\Cli\Commands\Modes;

use App\Modes\ConsoleExport;
use App\Modes\ConsoleStyles;
use App\Modes\ConsoleStyleStore;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * The list of the first cleaning of a console. It deletes nothing: the console's page does, once a person approved it.
 */
class CleaningCommand extends Command
{
    use EvoSixSystem;

    public function __construct(private readonly ConsoleStyles $styles, private readonly ConsoleStyleStore $store) {
        parent::__construct('modes:cleaning');
    }

    public static function getDefaultName(): ?string {
        return 'modes:cleaning';
    }

    public static function getDefaultDescription(): ?string {
        return 'List what the first cleaning of a console would delete, keep and write.';
    }

    protected function configure(): void {
        $this->addArgument('export', InputArgument::OPTIONAL, 'An export of the console\'s styles to keep and list; without it the last kept one');
        $this->addOption('system', null, InputOption::VALUE_REQUIRED, 'The system of the console');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        $system = self::system($input);
        /** @var string|null $file */
        $file = $input->getArgument('export');
        if ($file !== null) {
            $this->store->keepBackup((int) $system->id, ConsoleExport::fromFile($file));
        }
        try {
            $list = $this->styles->cleaning($system);
            $wanted = count($this->styles->wanted($system));
        } catch (RuntimeException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');
            return self::FAILURE;
        }

        $groups = ['Delete' => [], 'Keep (tournament styles)' => [], 'Written over by LAC' => []];
        foreach ($list as $style) {
            $groups[$style['kept'] ? 'Keep (tournament styles)' : ($style['remove'] ? 'Delete' : 'Written over by LAC')][] = $style['title'];
        }
        foreach ($groups as $heading => $titles) {
            $output->writeln($heading . ': ' . count($titles));
            foreach ($titles as $title) {
                $output->writeln('  ' . $title, OutputInterface::OUTPUT_RAW);
            }
        }
        $after = $wanted + count($groups['Keep (tournament styles)']);
        $output->writeln('LAC writes ' . $wanted . ' styles; the console then holds ' . $after . ' of at most ' . ConsoleStyles::MAX_STYLES . '.');

        return $after > ConsoleStyles::MAX_STYLES ? self::FAILURE : self::SUCCESS;
    }
}
