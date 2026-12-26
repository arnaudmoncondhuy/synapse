<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Console;

use ArnaudMoncondhuy\Synapse\Bridge\Doctrine\DoctrineConversations;
use ArnaudMoncondhuy\Synapse\Bridge\Doctrine\DoctrineHeldAnswerStore;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Chiffre les conversations et les réponses gardées rangées en clair, avec le chiffreur de l'application. Relancée, elle ne
 * reprend que ce qui reste.
 */
#[AsCommand(name: 'synapse:conversations:encrypt', description: 'Chiffre les conversations écrites avant que l\'application ne nomme un chiffreur.')]
final class EncryptConversationsCommand extends Command
{
    public function __construct(
        private readonly DoctrineConversations $conversations,
        private readonly ?DoctrineHeldAnswerStore $held = null,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $count = $this->conversations->encryptKept();
        $held = $this->held?->encryptKept() ?? 0;

        $output->writeln(0 === $count ? 'Toutes les conversations étaient déjà chiffrées.' : \sprintf('%d conversation(s) chiffrée(s).', $count));

        if (0 < $held) {
            $output->writeln(\sprintf('%d réponse(s) gardée(s) en attente d\'un accord, chiffrée(s).', $held));
        }

        return Command::SUCCESS;
    }
}
