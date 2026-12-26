<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Doctrine;

use ArnaudMoncondhuy\Synapse\HeldAnswer;
use ArnaudMoncondhuy\Synapse\HeldAnswerStore;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Doctrine\DBAL\Types\Types;

/**
 * Les réponses gardées en base, dans la table que décrit la correspondance Doctrine du paquet :
 * une ligne par clé. Une réponse se prend par un effacement conditionnel : seul l'appel qui efface
 * la ligne la rend.
 *
 * Avec le chiffreur de l'application, la réponse se range fermée. Une réponse qui ne s'ouvre pas ne se
 * reprend pas : elle compte comme absente.
 */
final readonly class DoctrineHeldAnswerStore implements HeldAnswerStore
{
    public const string TABLE = 'synapse_held_answer';

    private const array TYPES = [
        'answer' => Types::JSON,
        'held_at' => Types::DATETIME_IMMUTABLE,
        'expires_at' => Types::DATETIME_IMMUTABLE,
    ];

    public function __construct(
        private Connection $connection,
        private ConversationVault $vault = new ConversationVault(),
    ) {
    }

    public function hold(HeldAnswer $held): void
    {
        $this->connection->transactional(function (Connection $connection) use ($held): void {
            $connection->delete(self::TABLE, ['answer_key' => $held->key]);
            $connection->insert(self::TABLE, [
                'answer_key' => $held->key,
                'account' => $held->account,
                'purpose' => $held->purpose,
                'answer' => $this->vault->closes() ? $this->vault->sealValue($held->answer, $held->account) : $held->answer,
                'held_at' => $held->heldAt,
                'expires_at' => $held->expiresAt,
            ], self::TYPES);
        });
    }

    public function find(string $key): ?HeldAnswer
    {
        $row = $this->connection->createQueryBuilder()
            ->select('answer_key', 'account', 'purpose', 'answer', 'held_at', 'expires_at')
            ->from(self::TABLE)
            ->where('answer_key = :key')
            ->setParameter('key', $key)
            ->fetchAssociative();

        return false === $row ? null : $this->heldOf($row);
    }

    public function take(string $key, ?string $account, \DateTimeImmutable $now): ?HeldAnswer
    {
        $held = $this->find($key);

        if (null === $held || !$held->belongsTo($account) || !$held->stillHeldAt($now)) {
            return null;
        }

        $query = $this->connection->createQueryBuilder()
            ->delete(self::TABLE)
            ->where('answer_key = :key')
            ->andWhere('held_at = :held_at')
            ->andWhere('expires_at > :now')
            ->setParameter('key', $key)
            ->setParameter('held_at', $held->heldAt, Types::DATETIME_IMMUTABLE)
            ->setParameter('now', $now, Types::DATETIME_IMMUTABLE);

        if (null === $account) {
            $query->andWhere('account IS NULL');
        } else {
            $query->andWhere('account = :account')->setParameter('account', $account);
        }

        return 1 === (int) $query->executeStatement() ? $held : null;
    }

    public function drop(string $key): void
    {
        $this->connection->delete(self::TABLE, ['answer_key' => $key]);
    }

    public function dropExpired(\DateTimeImmutable $now): void
    {
        $this->connection->createQueryBuilder()
            ->delete(self::TABLE)
            ->where('expires_at <= :now')
            ->setParameter('now', $now, Types::DATETIME_IMMUTABLE)
            ->executeStatement();
    }

    /**
     * Chiffre les réponses gardées en clair. Une réponse reprise ou gardée à nouveau entre-temps reste
     * comme elle est.
     *
     * @return int le nombre de réponses chiffrées ; aucune quand l'application n'a pas la table
     *
     * @throws \LogicException sans chiffreur
     */
    public function encryptKept(): int
    {
        if (!$this->vault->closes()) {
            throw new \LogicException('Aucun chiffreur n\'est nommé : réglez synapse.conversation_cipher.');
        }

        $done = 0;

        foreach ($this->clear() as $row) {
            $held = $this->heldOf($row);

            if (null !== $held) {
                $done += (int) $this->connection->update(self::TABLE, ['answer' => $this->vault->sealValue($held->answer, $held->account)], ['answer_key' => $held->key, 'held_at' => $held->heldAt], self::TYPES);
            }
        }

        return $done;
    }

    /**
     * Si une réponse est encore gardée en clair.
     */
    public function keepsClearText(): bool
    {
        return [] !== $this->clear();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function clear(): array
    {
        try {
            $rows = $this->connection->fetchAllAssociative('SELECT answer_key, account, purpose, answer, held_at, expires_at FROM '.self::TABLE);
        } catch (TableNotFoundException) {
            return [];
        }

        return array_values(array_filter($rows, fn (array $row): bool => !ConversationVault::isSealed($this->connection->convertToPHPValue($row['answer'], Types::JSON))));
    }

    /**
     * @param array<string, mixed> $row
     */
    private function heldOf(array $row): ?HeldAnswer
    {
        $answer = $this->connection->convertToPHPValue($row['answer'], Types::JSON);
        $account = null === $row['account'] ? null : (string) $row['account'];

        if (ConversationVault::isSealed($answer)) {
            $answer = $this->vault->openValue($answer, $account);

            if (null === $answer) {
                return null;
            }
        }

        return new HeldAnswer(
            (string) $row['answer_key'],
            $account,
            (string) $row['purpose'],
            \is_array($answer) ? $answer : [],
            new \DateTimeImmutable((string) $row['held_at']),
            new \DateTimeImmutable((string) $row['expires_at']),
        );
    }
}
