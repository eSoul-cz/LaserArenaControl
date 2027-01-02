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
        $this->addOption('again', null, InputOption::VALUE_REQUIRED, 'A second export of the console, read now: it is compared with the kept one');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        $system = self::system($input);
        /** @var string|null $file */
        $file = $input->getArgument('export');
        /** @var string|null $again */
        $again = $input->getOption('again');
        try {
            if ($file !== null) {
                $this->store->keepBackup((int) $system->id, ConsoleExport::fromFile($file));
            }
            if ($again !== null) {
                $this->styles->verifyBackup($system, ConsoleExport::fromFile($again));
            }
            $list = $this->styles->cleaning($system);
            $planned = $this->styles->planned($system);
        } catch (RuntimeException | InvalidArgumentException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');
            return self::FAILURE;
        }

        $backup = $this->store->latest((int) $system->id);
        assert($backup !== null);
        $output->writeln(
            'Styles kept ' . $backup['takenAt'] . ($backup['verified']
                ? '; a second reading matched them.'
                : '. Nothing may be deleted before the console is read again and matches them (--again).'),
        );
        $groups = ['Delete' => [], 'Keep (tournament styles)' => [], 'Keep (read only in part, they could not be put back)' => []];
        foreach ($list as $style) {
            $groups[$style['remove'] ? 'Delete' : ($style['kept'] ? 'Keep (tournament styles)' : 'Keep (read only in part, they could not be put back)')][] = $style['title'];
        }
        $kept = [];
        foreach ($groups as $heading => $titles) {
            $output->writeln($heading . ': ' . count($titles));
            foreach ($titles as $title) {
                $output->writeln('  ' . $title, OutputInterface::OUTPUT_RAW);
                if ($heading !== 'Delete') {
                    $kept[mb_strtolower($title)] = true;
                }
            }
        }
        $after = count($planned) + count($kept);
        $output->writeln('LAC writes ' . count($planned) . ' styles; the console then holds ' . $after . ' of at most ' . ConsoleStyles::MAX_STYLES . '.');
        $taken = array_filter($planned, static fn (string $title): bool => isset($kept[mb_strtolower($title)]));
        foreach ($taken as $title) {
            $output->writeln('<error>LAC cannot write ' . $title . ': a style that stays has this title. Rename the named mode or that style.</error>');
        }

        return $after > ConsoleStyles::MAX_STYLES || $taken !== [] ? self::FAILURE : self::SUCCESS;
    }
}
