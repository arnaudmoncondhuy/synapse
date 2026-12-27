<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Console;

use ArnaudMoncondhuy\Synapse\Editing\SettingsEditor;
use ArnaudMoncondhuy\Synapse\Gateway\Gateway;
use ArnaudMoncondhuy\Synapse\Protections;
use ArnaudMoncondhuy\Synapse\SettingsStore;
use Doctrine\DBAL\Exception;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Dit ce qui manque au branchement du paquet, puis juge les réglages en vigueur au regard du code
 * d'aujourd'hui. Il échoue s'il manque une table ou de quoi ouvrir une page dont la route est
 * importée, et si les réglages laissent un usage sans modèle, un modèle sans prix, une monnaie sans
 * taux, ou des données hors de leur zone. Il signale les modèles bientôt retirés et les protections
 * coupées, et ne répare rien.
 * Avec --live, il pose à chaque modèle nommé une question d'un mot, et échoue si l'un d'eux ne
 * répond pas.
 */
#[AsCommand(name: 'synapse:doctor', description: 'Vérifie que le paquet est bien branché, et que les réglages de l\'IA permettent à chaque usage de partir et d\'être compté.')]
final class DoctorCommand extends Command
{
    public function __construct(
        private readonly SettingsEditor $editor,
        private readonly ?Gateway $gateway = null,
        private readonly ?SettingsStore $store = null,
        private readonly ?Wiring $wiring = null,
        private readonly ?Protections $protections = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('live', null, InputOption::VALUE_NONE, 'Essaie chaque modèle pour de vrai, par une question d\'un mot. Chaque essai se paie, et s\'écrit au journal sous l\'usage « synapse:doctor ».');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $missing = $this->wiring?->faults() ?? [];

        if ([] !== $missing) {
            $output->writeln('<error>Le branchement du paquet ne suffit pas :</error>');

            foreach ($missing as $fault) {
                $output->writeln('  - '.OutputFormatter::escape($fault));
            }
        }

        try {
            $faults = $this->editor->faultsOfCurrent();
            $warnings = [...$this->editor->warningsOfCurrent(), ...$this->protectionsOff()];
        } catch (Exception $failure) {
            if ([] === $missing) {
                throw $failure;
            }

            $output->writeln('Les réglages n\'ont pas pu être lus : relancer synapse:doctor une fois le branchement complété.');
            $this->mention($output);

            return Command::FAILURE;
        }

        if ([] !== $faults) {
            $output->writeln('<error>Les réglages en vigueur ne suffisent pas :</error>');

            foreach ($faults as $fault) {
                $output->writeln('  - '.$fault);
            }

            $this->mention($output, $warnings);

            return Command::FAILURE;
        }

        $this->mention($output, $warnings);
        $output->writeln('Les réglages permettent à chaque usage de partir et d\'être compté.');

        if ([] !== $missing) {
            return Command::FAILURE;
        }

        if (!$input->getOption('live')) {
            return Command::SUCCESS;
        }

        return $this->tryModels($output);
    }

    /**
     * Ce qui n'empêche rien se dit après ce qui manque.
     *
     * @param list<string> $warnings ce qu'il faut savoir des réglages en vigueur
     */
    private function mention(OutputInterface $output, array $warnings = []): void
    {
        foreach ($this->wiring?->notes() ?? [] as $note) {
            $output->writeln('<comment>À savoir :</comment> '.OutputFormatter::escape($note));
        }

        foreach ($warnings as $warning) {
            $output->writeln('<comment>À savoir :</comment> '.$warning);
        }
    }

    /**
     * @return list<string>
     */
    private function protectionsOff(): array
    {
        $off = $this->protections?->off() ?? [];

        return [] === $off ? [] : [\sprintf('ces protections sont coupées dans les réglages : %s.', OutputFormatter::escape(implode(', ', $off)))];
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
