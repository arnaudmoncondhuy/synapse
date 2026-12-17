<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Console;

use ArnaudMoncondhuy\Synapse\SettingsStore;
use ArnaudMoncondhuy\Synapse\SettingsVersion;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Écrit en JSON le document d'une version des réglages, la dernière par défaut, ou liste les
 * versions enregistrées.
 */
#[AsCommand(name: 'synapse:settings:export', description: 'Écrit en JSON les réglages de l\'IA, ou liste leurs versions.')]
final class ExportSettingsCommand extends Command
{
    private const int HISTORY_DEPTH = 500;

    public function __construct(private readonly SettingsStore $store)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('id', null, InputOption::VALUE_REQUIRED, 'L\'identifiant d\'une version passée.')
            ->addOption('history', null, InputOption::VALUE_NONE, 'Liste les versions au lieu d\'écrire un document.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (true === $input->getOption('history')) {
            foreach ($this->store->history(self::HISTORY_DEPTH) as $version) {
                $output->writeln(\sprintf('%s  %s  %s%s', $version->id, $version->savedAt->format('Y-m-d H:i:s'), $version->author, null === $version->note ? '' : '  — '.$version->note));
            }

            return Command::SUCCESS;
        }

        /** @var ?string $wanted */
        $wanted = $input->getOption('id');
        $version = null === $wanted ? $this->store->current() : $this->find($wanted);

        if (null === $version) {
            $output->writeln(null === $wanted ? '<error>Aucun réglage n\'est encore enregistré.</error>' : \sprintf('<error>Aucune version « %s » parmi les %d dernières.</error>', $wanted, self::HISTORY_DEPTH));

            return Command::FAILURE;
        }

        $output->writeln(json_encode($version->document, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_PRESERVE_ZERO_FRACTION | \JSON_THROW_ON_ERROR));

        return Command::SUCCESS;
    }

    private function find(string $id): ?SettingsVersion
    {
        foreach ($this->store->history(self::HISTORY_DEPTH) as $version) {
            if ($version->id === $id) {
                return $version;
            }
        }

        return null;
    }
}
