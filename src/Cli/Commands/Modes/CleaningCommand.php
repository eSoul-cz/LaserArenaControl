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
        $this->addArgument('export', InputArgument::OPTIONAL, 'An export of the console\'s styles to list, nothing of it is kept; without it the last kept reading');
        $this->addOption('system', null, InputOption::VALUE_REQUIRED, 'The system of the console');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        $system = self::system($input);
        /** @var string|null $file */
        $file = $input->getArgument('export');
        try {
            $export = $file !== null
                ? ConsoleExport::fromFile($file)
                : $this->store->latestBackup((int) $system->id) ?? throw new RuntimeException('Read the console\'s styles first.');
            $list = $this->styles->previewCleaning($system, $export);
            $plan = $this->styles->preview($system, $export, array_column(array_filter($list, static fn (array $style): bool => $style['remove']), 'seen', 'title'));
        } catch (RuntimeException | InvalidArgumentException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');
            return self::FAILURE;
        }

        $groups = [
            'Delete'                                                                   => [],
            'Replace with LAC\'s style of the same title'                              => [],
            'Yours to decide (a style somebody made has a title LAC writes)'           => [],
            'Yours to decide (music or effects were added)'                            => [],
            'Keep (tournament styles)'                                                 => [],
            'Keep (read only in part, they could not be put back)'                     => [],
        ];
        foreach ($list as $style) {
            $heading = match (true) {
                $style['kept']         => 'Keep (tournament styles)',
                ! $style['restorable'] => 'Keep (read only in part, they could not be put back)',
                $style['remove']       => $style['needed'] ? 'Replace with LAC\'s style of the same title' : 'Delete',
                $style['needed']       => 'Yours to decide (a style somebody made has a title LAC writes)',
                default                => 'Yours to decide (music or effects were added)',
            };
            $groups[$heading][] = $style['title'];
        }
        foreach ($groups as $heading => $titles) {
            if ($titles === []) {
                continue;
            }
            $output->writeln($heading . ': ' . count($titles));
            foreach ($titles as $title) {
                $output->writeln('  ' . $title, OutputInterface::OUTPUT_RAW);
            }
        }
        $after = count($export->styles) + count($plan->add) - count($plan->remove);
        $output->writeln('LAC writes ' . count($plan->styles) . ' styles; the console then holds ' . $after . ' of at most ' . ConsoleStyles::MAX_STYLES . '.');
        foreach ($plan->untouched as $style) {
            if ($style['code'] !== null) {
                $output->writeln('LAC does not write ' . $style['title'] . ': a style that stays has this title.', OutputInterface::OUTPUT_RAW);
            }
        }

        return self::SUCCESS;
    }
}
