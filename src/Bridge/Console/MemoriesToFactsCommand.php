<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Console;

use ArnaudMoncondhuy\Synapse\FactMemories;
use ArnaudMoncondhuy\Synapse\FactRefused;
use ArnaudMoncondhuy\Synapse\Facts;
use ArnaudMoncondhuy\Synapse\Memory;
use ArnaudMoncondhuy\Synapse\MemoryOrigin;
use ArnaudMoncondhuy\Synapse\MemoryScope;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Reprend les notes de l'ancienne table de la mémoire simple (synapse_memory) dans celle des faits,
 * chacune sous son identifiant : une note devient un fait que la personne a écrit, ou accepté. Une
 * note déjà reprise ne se refait pas : relancée, la commande ne refait rien. L'ancienne table
 * n'est ni vidée ni effacée.
 */
#[AsCommand(name: 'synapse:memories:to-facts', description: 'Reprend les notes de l\'ancienne mémoire simple dans la table des faits, sous leurs identifiants.')]
final class MemoriesToFactsCommand extends Command
{
    /** L'espace des identifiants refaits pour une note dont l'identifiant n'était pas un UUID. */
    private const string NAMESPACE = '6f1d3c52-6b0e-4d55-9a8e-2b4c8f1e7a90';

    public function __construct(
        private readonly Connection $connection,
        private readonly Facts $facts,
        private readonly FactMemories $memories,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!$this->connection->createSchemaManager()->tablesExist(['synapse_memory'])) {
            $output->writeln('Aucune ancienne mémoire à reprendre.');

            return Command::SUCCESS;
        }

        $taken = 0;
        $skipped = 0;
        $refused = 0;

        foreach ($this->connection->iterateAssociative('SELECT id, scope, account, subject, text, origin, author, at FROM synapse_memory ORDER BY at, id') as $row) {
            $id = (string) $row['id'];
            $id = Uuid::isValid($id) ? strtolower($id) : Uuid::v5(Uuid::fromString(self::NAMESPACE), $id)->toRfc4122();

            if (null !== $this->facts->get($id)) {
                ++$skipped;

                continue;
            }

            $at = $this->connection->convertToPHPValue($row['at'], Types::DATETIME_IMMUTABLE);
            $scope = MemoryScope::tryFrom((string) $row['scope']);
            $origin = MemoryOrigin::tryFrom((string) $row['origin']) ?? MemoryOrigin::Typed;

            if (!$at instanceof \DateTimeImmutable || null === $scope) {
                ++$refused;

                continue;
            }

            try {
                $this->memories->add(new Memory(
                    $id,
                    $scope,
                    null === $row['account'] ? null : (string) $row['account'],
                    null === $row['subject'] ? null : (string) $row['subject'],
                    (string) $row['text'],
                    $origin,
                    null === $row['author'] ? null : (string) $row['author'],
                    $at,
                ));
                ++$taken;
            } catch (\InvalidArgumentException|FactRefused $refusal) {
                $output->writeln(\sprintf('<comment>La note %s ne se reprend pas : %s</comment>', $id, $refusal->getMessage()));
                ++$refused;
            }
        }

        $output->writeln(\sprintf('%d note(s) reprise(s), %d déjà reprise(s), %d écartée(s).', $taken, $skipped, $refused));

        return 0 === $refused ? Command::SUCCESS : Command::FAILURE;
    }
}
