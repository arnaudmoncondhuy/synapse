<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Console;

use ArnaudMoncondhuy\Synapse\Editing\SettingsEditor;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Juge les réglages en vigueur au regard du code d'aujourd'hui, et échoue s'ils laissent un usage
 * sans modèle, un modèle sans prix ou une monnaie sans taux.
 */
#[AsCommand(name: 'synapse:doctor', description: 'Vérifie que les réglages de l\'IA permettent à chaque usage de partir et d\'être compté.')]
final class DoctorCommand extends Command
{
    public function __construct(private readonly SettingsEditor $editor)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $faults = $this->editor->faultsOfCurrent();

        if ([] === $faults) {
            $output->writeln('Les réglages permettent à chaque usage de partir et d\'être compté.');

            return Command::SUCCESS;
        }

        $output->writeln('<error>Les réglages en vigueur ne suffisent pas :</error>');

        foreach ($faults as $fault) {
            $output->writeln('  - '.$fault);
        }

        return Command::FAILURE;
    }
}
