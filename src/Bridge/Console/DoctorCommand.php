<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Console;

use ArnaudMoncondhuy\Synapse\Editing\SettingsEditor;
use ArnaudMoncondhuy\Synapse\Gateway\Gateway;
use ArnaudMoncondhuy\Synapse\SettingsStore;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Juge les réglages en vigueur au regard du code d'aujourd'hui, et échoue s'ils laissent un usage
 * sans modèle, un modèle sans prix, une monnaie sans taux, ou des données hors de leur zone. Il
 * signale les modèles bientôt retirés. Avec --live, il pose à chaque modèle nommé une question
 * d'un mot, et échoue si l'un d'eux ne répond pas.
 */
#[AsCommand(name: 'synapse:doctor', description: 'Vérifie que les réglages de l\'IA permettent à chaque usage de partir et d\'être compté.')]
final class DoctorCommand extends Command
{
    public function __construct(
        private readonly SettingsEditor $editor,
        private readonly ?Gateway $gateway = null,
        private readonly ?SettingsStore $store = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('live', null, InputOption::VALUE_NONE, 'Essaie chaque modèle pour de vrai, par une question d\'un mot. Chaque essai se paie, et s\'écrit au journal sous l\'usage « synapse:doctor ».');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $faults = $this->editor->faultsOfCurrent();

        foreach ($this->editor->warningsOfCurrent() as $warning) {
            $output->writeln('<comment>À savoir :</comment> '.$warning);
        }

        if ([] !== $faults) {
            $output->writeln('<error>Les réglages en vigueur ne suffisent pas :</error>');

            foreach ($faults as $fault) {
                $output->writeln('  - '.$fault);
            }

            return Command::FAILURE;
        }

        $output->writeln('Les réglages permettent à chaque usage de partir et d\'être compté.');

        if (!$input->getOption('live')) {
            return Command::SUCCESS;
        }

        return $this->tryModels($output);
    }

    private function tryModels(OutputInterface $output): int
    {
        $settings = $this->store?->current()?->settings();

        if (null === $this->gateway || null === $settings) {
            $output->writeln('<error>Les modèles ne peuvent pas être essayés : la porte n\'est pas branchée.</error>');

            return Command::FAILURE;
        }

        $silent = 0;

        foreach ($settings->usedModels() as $name) {
            $route = $settings->model($name);
            $started = hrtime(true);
            $reason = $this->gateway->probe($name);
            $took = number_format((hrtime(true) - $started) / 1e9, 1, ',', ' ');
            $where = \sprintf('« %s » (%s, région %s)', $name, $route->model ?? $name, $route->region ?? 'non dite');

            if (null === $reason) {
                $output->writeln(\sprintf('  ✓ %s répond, en %s s.', $where, $took));
            } else {
                ++$silent;
                $output->writeln(\sprintf('  ✗ %s ne répond pas, après %s s : %s', $where, $took, $reason));
            }
        }

        return 0 === $silent ? Command::SUCCESS : Command::FAILURE;
    }
}
