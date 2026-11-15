<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Console;

use ArnaudMoncondhuy\Authorization\CallsNoUseCase;
use ArnaudMoncondhuy\Synapse\Engine\Synapse;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Remet en route les travaux dont le programme a disparu, et annule ceux dont la décision
 * attendue n'est jamais venue. À lancer à intervalle régulier.
 */
#[CallsNoUseCase('remet en route des travaux déjà acceptés : leurs droits sont jugés pour leur acteur, avant chaque outil')]
#[AsCommand(
    name: 'synapse:runs:recover',
    description: 'Remet en route les travaux dont le programme a disparu, et annule ceux dont la décision n\'est jamais venue.',
)]
final class RecoverRunsCommand extends Command
{
    public function __construct(
        private readonly Synapse $synapse,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $recovered = $this->synapse->recover();

        $output->writeln(0 === $recovered ? 'Aucun travail à remettre en route ni à annuler.' : \sprintf('%d travail(s) remis en route ou annulés.', $recovered));

        return Command::SUCCESS;
    }
}
