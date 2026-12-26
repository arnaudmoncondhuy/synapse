<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Console;

use ArnaudMoncondhuy\Synapse\CallTraces;
use Psr\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Efface les traces qui ont passé leur âge, même quand elles sont coupées ou que plus aucun appel ne
 * passe : une trace ne s'efface sinon qu'au passage d'un autre appel tracé.
 */
#[AsCommand(name: 'synapse:traces:purge', description: 'Efface les traces plus vieilles que leur durée de garde.')]
final class PurgeTracesCommand extends Command
{
    public function __construct(
        private readonly CallTraces $traces,
        private readonly ClockInterface $clock,
        private readonly int $days,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('all', null, InputOption::VALUE_NONE, 'Efface toutes les traces, quel que soit leur âge.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $before = true === $input->getOption('all') ? '+1 second' : \sprintf('-%d days', $this->days);
        $count = $this->traces->purge($this->clock->now()->modify($before));

        $output->writeln(0 === $count ? 'Aucune trace à effacer.' : \sprintf('%d trace(s) effacée(s).', $count));

        return Command::SUCCESS;
    }
}
