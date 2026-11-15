<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Console;

use ArnaudMoncondhuy\Synapse\Engine\Synapse;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Remet en route les travaux dont le programme a disparu. À lancer à intervalle régulier.
 */
#[AsCommand(
    name: 'synapse:runs:recover',
    description: 'Remet en route les travaux dont le programme a disparu.',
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

        $output->writeln(0 === $recovered ? 'Aucun travail à remettre en route.' : \sprintf('%d travail(s) remis en route.', $recovered));

        return Command::SUCCESS;
    }
}
