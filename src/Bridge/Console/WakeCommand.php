<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Console;

use ArnaudMoncondhuy\Synapse\Agent\Wake\TwoStageWaker;
use ArnaudMoncondhuy\Synapse\Agent\Wake\Waker;
use ArnaudMoncondhuy\Synapse\Initiative;
use ArnaudMoncondhuy\Synapse\InitiativeOutcome;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Fait passer les réveils dont c'est l'heure, simples et à deux étages, puis sonner les mots
 * gardés dont l'heure est venue. Elle se lance à intervalle régulier, par le planificateur du
 * serveur : chaque réveil dit lui-même quand c'est son heure.
 */
#[AsCommand(name: 'synapse:wake', description: 'Fait passer les réveils de l\'assistant dont c\'est l\'heure.')]
final class WakeCommand extends Command
{
    public function __construct(
        private readonly Waker $waker,
        private readonly ?TwoStageWaker $twoStage = null,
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
        $simple = $this->waker->names();
        $staged = $this->twoStage?->names() ?? [];
        $names = [...$simple, ...$staged];

        if (\is_string($only) && !\in_array($only, $names, true)) {
            $output->writeln(\sprintf('<error>Aucune initiative ne s\'appelle « %s ». Les initiatives : %s.</error>', $only, implode(', ', $names) ?: 'aucun'));

            return Command::FAILURE;
        }

        $only = \is_string($only) ? $only : null;
        $force = (bool) $input->getOption('force');
        $initiatives = null === $only || \in_array($only, $simple, true) ? $this->waker->run($only, $force) : [];

        if (null !== $this->twoStage && (null === $only || \in_array($only, $staged, true))) {
            $initiatives = [...$initiatives, ...$this->twoStage->run($only, $force)];
        }

        foreach ($initiatives as $initiative) {
            $output->writeln(\sprintf('%s  %s — %s%s', $initiative->outcome->label(), $initiative->wake, $initiative->account, null === $initiative->reason ? '' : ' : '.$initiative->reason));
        }

        $output->writeln(\sprintf('%d passage(s).', \count($initiatives)));

        return [] === array_filter($initiatives, static fn (Initiative $initiative): bool => InitiativeOutcome::Failed === $initiative->outcome) ? Command::SUCCESS : Command::FAILURE;
    }
}
