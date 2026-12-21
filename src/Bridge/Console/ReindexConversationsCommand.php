<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Console;

use ArnaudMoncondhuy\Synapse\Bridge\Doctrine\DoctrineConversations;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Range à part, dans la table des messages, le texte à plat, les données jointes et le nom de leurs
 * clés des messages écrits avant que la table ne les garde : sans cela, la recherche dans les fils
 * ne les trouve pas. Relancée, elle ne refait rien.
 */
#[AsCommand(name: 'synapse:conversations:reindex', description: 'Range le texte et les données des messages anciens, pour que la recherche dans les fils les trouve.')]
final class ReindexConversationsCommand extends Command
{
    public function __construct(
        private readonly DoctrineConversations $conversations,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('batch', null, InputOption::VALUE_REQUIRED, 'Combien de messages à la fois.', '500');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $count = $this->conversations->reindex(max(1, (int) $input->getOption('batch')));

        $output->writeln(0 === $count ? 'Tous les messages étaient déjà rangés.' : \sprintf('%d message(s) rangé(s).', $count));

        return Command::SUCCESS;
    }
}
