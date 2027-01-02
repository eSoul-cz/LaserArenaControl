<?php

declare(strict_types=1);

namespace App\Cli\Commands\Modes;

use App\Modes\ArenaModes;
use App\Modes\ConsoleExport;
use App\Modes\ConsoleStyleStore;
use App\Modes\Import\ImportReportText;
use App\Modes\Import\PodProposal;
use App\Modes\Import\StyleImport;
use App\Modes\ModeEditor;
use Lsr\LgDomain\Exception\InvalidModeSettings;
use Lsr\LgDomain\Mode\Fork\ModeFork;
use Lsr\LgDomain\Mode\Pod\PodSlot;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Shows what an export of a console's styles is in terms of the release's modes; saves only with `--approve`.
 */
class ImportStylesCommand extends Command
{
    use EvoSixSystem;

    public function __construct(
        private readonly ArenaModes        $modes,
        private readonly ModeEditor        $editor,
        private readonly ConsoleStyleStore $store,
        private readonly StyleImport       $import,
    ) {
        parent::__construct('modes:import');
    }

    public static function getDefaultName(): ?string {
        return 'modes:import';
    }

    public static function getDefaultDescription(): ?string {
        return 'Compare an export of a console\'s styles with the modes; with --approve keep it and the arena\'s pods.';
    }

    protected function configure(): void {
        $this->addArgument('export', InputArgument::REQUIRED, 'The export of the console\'s styles (lac-profiles/1)');
        $this->addOption('system', null, InputOption::VALUE_REQUIRED, 'The system the export is from');
        $this->addOption('approve', null, InputOption::VALUE_NONE, 'The report was read: keep the export and, when no pods are set, the proposed ones');
        $this->addOption('differences', null, InputOption::VALUE_NONE, 'With --approve: keep the arena\'s differences of the modes too');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        /** @var string $file */
        $file = $input->getArgument('export');
        $export = ConsoleExport::fromFile($file);
        if ($export->system !== 'evo6') {
            $output->writeln('<error>Only EVO-6 consoles are set up by LAC.</error>');
            return self::FAILURE;
        }
        $modes = $this->modes->all();
        $layout = $this->modes->layout();
        $proposed = ! array_any($layout->slots, static fn (PodSlot $slot): bool => $slot->installed);
        if ($proposed) {
            $layout = PodProposal::from($export);
        }
        $report = $this->import->report($export, $modes, $layout);
        $text = new ImportReportText($modes);

        $output->writeln($proposed ? 'Pods as the console\'s styles show them:' : 'The arena\'s pods:');
        $output->writeln($text->pods($layout), OutputInterface::OUTPUT_RAW);
        $output->writeln($text->styles($report), OutputInterface::OUTPUT_RAW);
        $output->writeln('');
        $output->writeln('Differences of the arena that --differences would keep: ' . (count($report->forks) === 0 ? 'none' : implode(', ', array_keys($report->forks))));

        if ( ! $input->getOption('approve')) {
            $output->writeln('Nothing is saved. Read the report and run again with --approve.');
            return self::SUCCESS;
        }

        $system = self::system($input);
        $this->store->keepBackup((int) $system->id, $export);
        $output->writeln('The export is kept.');
        if ($proposed) {
            $this->editor->saveLayout($layout);
            $output->writeln('The pods are saved.');
        }
        if ( ! $input->getOption('differences')) {
            return self::SUCCESS;
        }
        $failed = false;
        foreach ($report->forks as $code => $fork) {
            try {
                $this->editor->saveFork($this->added((string) $code, $fork));
                $output->writeln('Saved the differences of ' . $code . '.');
            } catch (InvalidModeSettings $e) {
                $failed = true;
                $output->writeln('<error>The differences of ' . $code . ' were not saved: ' . $e->getMessage() . '</error>');
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /** The differences on top of what the arena's fork already changes */
    private function added(string $code, ModeFork $differences): ModeFork {
        $fork = $this->editor->fork($code);
        if ($fork === null) {
            return $differences;
        }

        return new ModeFork(
            $code,
            $fork->name,
            $fork->description,
            $fork->public,
            array_replace($fork->settings, $differences->settings),
            $fork->removedSettings,
            $fork->presets,
            $fork->pods,
            $fork->rules,
            array_replace_recursive($fork->advanced, $differences->advanced),
            $fork->approvedFingerprint,
        );
    }
}
