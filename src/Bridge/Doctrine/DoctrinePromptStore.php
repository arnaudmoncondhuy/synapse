<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Doctrine;

use ArnaudMoncondhuy\Synapse\PromptStore;
use ArnaudMoncondhuy\Synapse\PromptVersion;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\DBAL\Types\Types;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Les versions des consignes en base, dans la table que décrit la correspondance Doctrine du
 * paquet.
 *
 * Les versions en vigueur sont lues une fois par requête, ou par message dans un worker, puis
 * gardées jusqu'à la remise à zéro des services. La dernière se reconnaît à son identifiant, qui
 * suit l'ordre des enregistrements même quand l'heure recule.
 */
final class DoctrinePromptStore implements PromptStore, ResetInterface
{
    public const string TABLE = 'synapse_prompt_version';

    /** @var array<string, PromptVersion>|null */
    private ?array $current = null;

    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    public function current(): array
    {
        return $this->current ??= array_column($this->read($this->select()
            ->where('v.id = (SELECT l.id FROM '.self::TABLE.' l WHERE l.prompt = v.prompt ORDER BY l.id DESC LIMIT 1)')), null, 'prompt');
    }

    public function add(PromptVersion $version): void
    {
        $this->connection->insert(self::TABLE, [
            'id' => $version->id,
            'prompt' => $version->prompt,
            'saved_at' => $version->savedAt,
            'author' => $version->author,
            'note' => $version->note,
            'text' => $version->text,
            'origin' => $version->origin,
        ], ['saved_at' => Types::DATETIME_IMMUTABLE]);

        $this->current = null;
    }

    public function history(string $prompt, int $limit = 50): array
    {
        return $this->read($this->select()
            ->where('v.prompt = :prompt')
            ->setParameter('prompt', $prompt)
            ->orderBy('v.id', 'DESC')
            ->setMaxResults($limit));
    }

    public function reset(): void
    {
        $this->current = null;
    }

    private function select(): QueryBuilder
    {
        return $this->connection->createQueryBuilder()
            ->select('v.id', 'v.prompt', 'v.saved_at', 'v.author', 'v.note', 'v.text', 'v.origin')
            ->from(self::TABLE, 'v');
    }

    /**
     * @return list<PromptVersion>
     */
    private function read(QueryBuilder $query): array
    {
        $versions = [];

        foreach ($query->fetchAllAssociative() as $row) {
            $savedAt = $this->connection->convertToPHPValue($row['saved_at'], Types::DATETIME_IMMUTABLE);
            \assert($savedAt instanceof \DateTimeImmutable);

            $versions[] = new PromptVersion(
                (string) $row['id'],
                (string) $row['prompt'],
                $savedAt,
                (string) $row['author'],
                null === $row['note'] ? null : (string) $row['note'],
                null === $row['text'] ? null : (string) $row['text'],
                (string) $row['origin'],
            );
        }

        return $versions;
    }
}
