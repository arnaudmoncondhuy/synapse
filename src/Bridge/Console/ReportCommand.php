<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Console;

use ArnaudMoncondhuy\Synapse\Bridge\Report\DailyReport;
use ArnaudMoncondhuy\Synapse\CallLog;
use ArnaudMoncondhuy\Synapse\PurposeNames;
use ArnaudMoncondhuy\Synapse\SettingsStore;
use Psr\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Helper\TableSeparator;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Ce que l'IA a fait ces derniers jours : pour chaque jour, usage et modèle, combien d'appels,
 * combien ont échoué et pourquoi, combien de temps ont pris ceux qui ont répondu (le temps
 * habituel, au milieu, et le plus long), et ce qu'ils ont coûté, face au plafond du jour.
 */
#[AsCommand(name: 'synapse:report', description: 'Montre les appels aux modèles des derniers jours, leurs échecs et leur dépense.')]
final class ReportCommand extends Command
{
    public function __construct(
        private readonly CallLog $log,
        private readonly SettingsStore $store,
        private readonly ClockInterface $clock,
        private readonly PurposeNames $names = new PurposeNames(),
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('days', null, InputOption::VALUE_REQUIRED, 'Combien de jours, aujourd\'hui compris.', '7');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $days = max(1, (int) $input->getOption('days'));
        $since = $this->clock->now()->setTime(0, 0)->modify(\sprintf('-%d days', $days - 1));
        $tallies = $this->log->tally($since);
        $daily = $this->store->current()?->settings()->daily;

        if ([] === $tallies) {
            $output->writeln(\sprintf('Aucun appel depuis le %s.', $since->format('d/m/Y')));

            return Command::SUCCESS;
        }

        $table = new Table($output);
        $table->setHeaders(['Jour', 'Usage', 'Modèle (région)', 'Appels', 'Échecs', 'Durée habituelle / plus longue', 'Dépense']);
        $previous = null;

        foreach (DailyReport::byDay($tallies) as $day => $rows) {
            if (null !== $previous) {
                $table->addRow(new TableSeparator());
            }

            $previous = $day;

            foreach ($rows as $row) {
                $failures = [] === $row['reasons'] ? '0' : implode(', ', array_map(static fn (string $reason, int $count): string => $count.' '.$reason, array_keys($row['reasons']), $row['reasons']));
                [$usual, $longest] = DailyReport::durations($row['durations']);
                $durations = null === $usual ? '—' : DailyReport::seconds($usual).' / '.DailyReport::seconds($longest);
                $label = $this->names->label($row['purpose']);
                $table->addRow([$day, null === $label ? $row['purpose'] : $label.' ('.$row['purpose'].')', $row['model'].' ('.($row['region'] ?? '—').')', $row['calls'], $failures, $durations, DailyReport::money($row['spent'])]);
            }

            $ceiling = null === $daily ? '' : ' / plafond '.DailyReport::money([$daily]);
            $total = DailyReport::total(array_merge(...array_map(static fn (array $row): array => $row['spent'], $rows)));
            $table->addRow(['', '<comment>total du jour</comment>', '', '', '', '', DailyReport::money($total).$ceiling]);
        }

        $table->render();

        return Command::SUCCESS;
    }
}
