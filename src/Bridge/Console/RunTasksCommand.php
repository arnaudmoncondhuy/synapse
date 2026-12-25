<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Console;

use ArnaudMoncondhuy\Synapse\Schedule\DueTasks;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Passe ce qui est dû : les tâches que l'assistant a posées, et les tâches horloge déclarées dont
 * l'application donne l'exécutant. Elle se lance chaque minute, par le planificateur du serveur.
 *
 * Deux passages qui se chevauchent sur la même machine ne tournent pas ensemble : le second
 * s'arrête aussitôt. Sur deux machines, chaque tâche reste prise par un seul passage, en base.
 */
#[AsCommand(name: self::NAME, description: 'Passe ce qui est dû : les tâches posées par l\'assistant et les tâches déclarées que le paquet fait passer.')]
final class RunTasksCommand extends Command
{
    public const string NAME = 'synapse:tasks:run';

    /**
     * @param string $lock le fichier qui empêche deux passages de tourner ensemble sur cette machine
     */
    public function __construct(
        private readonly DueTasks $due,
        private readonly string $lock,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!is_dir(\dirname($this->lock))) {
            @mkdir(\dirname($this->lock), 0o777, true);
        }

        $handle = @fopen($this->lock, 'c');

        if (false === $handle) {
            $output->writeln(\sprintf('<error>Le verrou « %s » ne s\'ouvre pas.</error>', $this->lock));

            return Command::FAILURE;
        }

        try {
            if (!flock($handle, \LOCK_EX | \LOCK_NB)) {
                $output->writeln('Un autre passage est en cours : celui-ci s\'arrête.');

                return Command::SUCCESS;
            }

            $passes = $this->due->run();

            foreach ($passes as $pass) {
                $output->writeln(\sprintf('%s  %s%s%s', $pass['outcome'], $pass['task'], null === $pass['account'] ? '' : ' — '.$pass['account'], null === $pass['reason'] ? '' : ' : '.$pass['reason']));
            }

            $output->writeln(\sprintf('%d passage(s).', \count($passes)));

            return [] === array_filter($passes, static fn (array $pass): bool => $pass['failed']) ? Command::SUCCESS : Command::FAILURE;
        } finally {
            flock($handle, \LOCK_UN);
            fclose($handle);
        }
    }
}
