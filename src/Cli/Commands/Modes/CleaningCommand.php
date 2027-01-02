<?php

declare(strict_types=1);

namespace App\Cli\Commands\Modes;

use App\Modes\ConsoleExport;
use App\Modes\ConsoleStyles;
use App\Modes\ConsoleStyleStore;
use InvalidArgumentException;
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
        try {
            if ($file !== null) {
                $this->store->keepBackup((int) $system->id, ConsoleExport::fromFile($file));
            }
            $list = $this->styles->cleaning($system);
            $planned = $this->styles->planned($system);
        } catch (RuntimeException | InvalidArgumentException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');
            return self::FAILURE;
        }

        $backup = $this->store->latest((int) $system->id);
        assert($backup !== null);
        $output->writeln('Styles kept ' . $backup['takenAt'] . '.');
        $groups = [
            'Delete'                                             => [],
            'Replace with LAC\'s style of the same title'        => [],
            'Keep (tournament styles)'                           => [],
            'Keep (read only in part, they could not be put back)' => [],
        ];
        $kept = [];
        foreach ($list as $style) {
            $heading = match (true) {
                $style['kept']     => 'Keep (tournament styles)',
                ! $style['remove'] => 'Keep (read only in part, they could not be put back)',
                $style['needed']   => 'Replace with LAC\'s style of the same title',
                default            => 'Delete',
            };
            $groups[$heading][] = $style['title'];
            if ( ! $style['remove']) {
                $kept[mb_strtolower($style['title'])] = true;
            }
        }
        foreach ($groups as $heading => $titles) {
            $output->writeln($heading . ': ' . count($titles));
            foreach ($titles as $title) {
                $output->writeln('  ' . $title, OutputInterface::OUTPUT_RAW);
            }
        }
        $taken = array_filter($planned, static fn (string $title): bool => isset($kept[mb_strtolower($title)]));
        $writes = count($planned) - count($taken);
        $after = $writes + count($kept);
        $output->writeln('LAC writes ' . $writes . ' styles; the console then holds ' . $after . ' of at most ' . ConsoleStyles::MAX_STYLES . '.');
        foreach ($taken as $title) {
            $output->writeln('LAC does not write ' . $title . ': a style that stays has this title.', OutputInterface::OUTPUT_RAW);
        }

        return $after > ConsoleStyles::MAX_STYLES ? self::FAILURE : self::SUCCESS;
    }
}
