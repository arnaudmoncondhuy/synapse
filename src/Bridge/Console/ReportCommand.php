<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Console;

use ArnaudMoncondhuy\Synapse\CallLog;
use ArnaudMoncondhuy\Synapse\CallTally;
use ArnaudMoncondhuy\Synapse\Money;
use ArnaudMoncondhuy\Synapse\Outcome;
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

        foreach (self::byDay($tallies) as $day => $rows) {
            if (null !== $previous) {
                $table->addRow(new TableSeparator());
            }

            $previous = $day;
            $total = [];

            foreach ($rows as $row) {
                $table->addRow([$day, $row['purpose'], $row['model'], $row['calls'], $row['failures'], self::durations($row['durations']), self::money($row['spent'])]);

                foreach ($row['spent'] as $money) {
                    $total[$money->currency->value] = isset($total[$money->currency->value]) ? $total[$money->currency->value]->plus($money) : $money;
                }
            }

            $ceiling = null === $daily ? '' : ' / plafond '.self::money([$daily]);
            $table->addRow(['', '<comment>total du jour</comment>', '', '', '', '', self::money(array_values($total)).$ceiling]);
        }

        $table->render();

        return Command::SUCCESS;
    }

    /**
     * @param list<CallTally> $tallies
     *
     * @return array<string, list<array{purpose: string, model: string, calls: int, failures: string, durations: list<int>, spent: list<Money>}>>
     */
    private static function byDay(array $tallies): array
    {
        $grouped = [];

        foreach ($tallies as $tally) {
            $model = $tally->model.' ('.($tally->region ?? '—').')';
            $key = $tally->purpose."\0".$model;
            $row = $grouped[$tally->day][$key] ?? ['purpose' => $tally->purpose, 'model' => $model, 'calls' => 0, 'reasons' => [], 'durations' => [], 'spent' => []];
            $row['calls'] += $tally->calls;

            if (Outcome::Answered === $tally->outcome) {
                $row['durations'] = [...$row['durations'], ...$tally->durations];
            } else {
                $reason = $tally->error ?? $tally->outcome->value;
                $row['reasons'][$reason] = ($row['reasons'][$reason] ?? 0) + $tally->calls;
            }

            $currency = $tally->spent->currency->value;
            $row['spent'][$currency] = isset($row['spent'][$currency]) ? $row['spent'][$currency]->plus($tally->spent) : $tally->spent;
            $grouped[$tally->day][$key] = $row;
        }

        return array_map(static fn (array $rows): array => array_values(array_map(static fn (array $row): array => [
            'purpose' => $row['purpose'],
            'model' => $row['model'],
            'calls' => $row['calls'],
            'failures' => [] === $row['reasons'] ? '0' : implode(', ', array_map(static fn (string $reason, int $count): string => $count.' '.$reason, array_keys($row['reasons']), $row['reasons'])),
            'durations' => $row['durations'],
            'spent' => array_values($row['spent']),
        ], $rows)), $grouped);
    }

    /**
     * @param list<int> $durations en millisecondes
     */
    private static function durations(array $durations): string
    {
        if ([] === $durations) {
            return '—';
        }

        sort($durations);
        $seconds = static fn (int $ms): string => number_format($ms / 1000, 1, ',', ' ').' s';

        return $seconds($durations[intdiv(\count($durations), 2)]).' / '.$seconds($durations[\count($durations) - 1]);
    }

    /**
     * @param list<Money> $amounts
     */
    private static function money(array $amounts): string
    {
        return [] === $amounts ? '0' : implode(' + ', array_map(static fn (Money $money): string => \sprintf('%s %s', number_format($money->amount(), 4, ',', ' '), $money->currency->value), $amounts));
    }
}
