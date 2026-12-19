<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Console;

use ArnaudMoncondhuy\Synapse\Agent\Wake\Waker;
use ArnaudMoncondhuy\Synapse\InitiativeOutcome;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Fait passer les réveils dont c'est l'heure. Elle se lance à intervalle régulier, par le
 * planificateur du serveur : chaque réveil dit lui-même quand c'est son heure.
 */
#[AsCommand(name: 'synapse:wake', description: 'Fait passer les réveils de l\'assistant dont c\'est l\'heure.')]
final class WakeCommand extends Command
{
    public function __construct(
        private readonly Waker $waker,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('reveil', null, InputOption::VALUE_REQUIRED, 'Seulement ce réveil.')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Sans attendre son heure.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $only = $input->getOption('reveil');

        if (\is_string($only) && !\in_array($only, $this->waker->names(), true)) {
            $output->writeln(\sprintf('<error>Aucune initiative ne s\'appelle « %s ». Les initiatives : %s.</error>', $only, implode(', ', $this->waker->names()) ?: 'aucun'));

            return Command::FAILURE;
        }

        $initiatives = $this->waker->run(\is_string($only) ? $only : null, (bool) $input->getOption('force'));

        foreach ($initiatives as $initiative) {
            $output->writeln(\sprintf('%s  %s — %s%s', $initiative->outcome->label(), $initiative->wake, $initiative->account, null === $initiative->reason ? '' : ' : '.$initiative->reason));
        }

        $output->writeln(\sprintf('%d passage(s).', \count($initiatives)));

        return [] === array_filter($initiatives, static fn ($initiative): bool => InitiativeOutcome::Failed === $initiative->outcome) ? Command::SUCCESS : Command::FAILURE;
    }
}
