<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Doctrine;

use ArnaudMoncondhuy\Synapse\Initiative;
use ArnaudMoncondhuy\Synapse\KeptWord;
use ArnaudMoncondhuy\Synapse\KeptWords;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\DBAL\Types\Types;

/**
 * Les mots gardés en base, dans la table que décrit la correspondance Doctrine du paquet. Un mot se
 * prend ou tombe par une mise à jour conditionnelle : seul l'appel qui change la ligne réussit.
 */
final readonly class DoctrineKeptWords implements KeptWords
{
    public const string TABLE = 'synapse_kept_word';

    private const array COLUMNS = ['id', 'wake', 'account', 'initiative', 'text', 'kept_at', 'ring_at', 'leaving', 'about', 'until_at', 'rung_at', 'fell_at', 'fell'];

    public function __construct(
        private Connection $connection,
    ) {
    }

    public function keep(KeptWord $word): void
    {
        $this->connection->insert(self::TABLE, [
            'id' => $word->id,
            'wake' => $word->wake,
            'account' => $word->account,
            'initiative' => $word->initiative,
            'text' => $word->text,
            'kept_at' => $word->keptAt,
            'ring_at' => $word->ringAt,
            'leaving' => $word->leaving,
            'about' => [] === $word->about ? null : $word->about,
            'until_at' => $word->until,
            'rung_at' => $word->rungAt,
            'fell_at' => $word->fellAt,
            'fell' => $word->fell,
        ], [
            'kept_at' => Types::DATETIME_IMMUTABLE,
            'ring_at' => Types::DATETIME_IMMUTABLE,
            'about' => Types::JSON,
            'until_at' => Types::DATETIME_IMMUTABLE,
            'rung_at' => Types::DATETIME_IMMUTABLE,
            'fell_at' => Types::DATETIME_IMMUTABLE,
        ]);
    }

    public function waiting(string $account): array
    {
        return $this->read($this->waitingOnes()
            ->andWhere('account = :account')
            ->setParameter('account', $account)
            ->orderBy('kept_at', 'ASC')
            ->addOrderBy('id', 'ASC'));
    }

    public function due(\DateTimeImmutable $now): array
    {
        return $this->read($this->waitingOnes()
            ->andWhere('ring_at <= :now OR until_at <= :now')
            ->setParameter('now', $now, Types::DATETIME_IMMUTABLE)
            ->orderBy('kept_at', 'ASC')
            ->addOrderBy('id', 'ASC'));
    }

    public function leaving(string $account, string $place): array
    {
        return $this->read($this->waitingOnes()
            ->andWhere('account = :account')
            ->andWhere('leaving = :place')
            ->setParameter('account', $account)
            ->setParameter('place', $place)
            ->orderBy('kept_at', 'ASC')
            ->addOrderBy('id', 'ASC'));
    }

    public function claim(string $id, \DateTimeImmutable $now): bool
    {
        return 1 === (int) $this->connection->createQueryBuilder()
            ->update(self::TABLE)
            ->set('rung_at', ':now')
            ->where('id = :id')
            ->andWhere('rung_at IS NULL')
            ->andWhere('fell_at IS NULL')
            ->setParameter('id', $id)
            ->setParameter('now', $now, Types::DATETIME_IMMUTABLE)
            ->executeStatement();
    }

    public function fall(string $id, \DateTimeImmutable $now, string $reason): bool
    {
        return 1 === (int) $this->connection->createQueryBuilder()
            ->update(self::TABLE)
            ->set('fell_at', ':now')
            ->set('fell', ':reason')
            ->where('id = :id')
            ->andWhere('rung_at IS NULL')
            ->andWhere('fell_at IS NULL')
            ->setParameter('id', $id)
            ->setParameter('now', $now, Types::DATETIME_IMMUTABLE)
            ->setParameter('reason', mb_substr($reason, 0, Initiative::REASON_LENGTH))
            ->executeStatement();
    }

    public function since(string $account, \DateTimeImmutable $since): array
    {
        return $this->read($this->connection->createQueryBuilder()
            ->select(...self::COLUMNS)
            ->from(self::TABLE)
            ->where('account = :account')
            ->andWhere('kept_at >= :since')
            ->setParameter('account', $account)
            ->setParameter('since', $since, Types::DATETIME_IMMUTABLE)
            ->orderBy('kept_at', 'DESC')
            ->addOrderBy('id', 'DESC'));
    }

    private function waitingOnes(): QueryBuilder
    {
        return $this->connection->createQueryBuilder()
            ->select(...self::COLUMNS)
            ->from(self::TABLE)
            ->where('rung_at IS NULL')
            ->andWhere('fell_at IS NULL');
    }

    /**
     * @return list<KeptWord>
     */
    private function read(QueryBuilder $query): array
    {
        $connection = $this->connection;
        $moment = static function (mixed $value) use ($connection): ?\DateTimeImmutable {
            $converted = null === $value ? null : $connection->convertToPHPValue($value, Types::DATETIME_IMMUTABLE);

            return $converted instanceof \DateTimeImmutable ? $converted : null;
        };

        return array_values(array_map(static function (array $row) use ($moment): KeptWord {
            $keptAt = $moment($row['kept_at']);
            $until = $moment($row['until_at']);
            \assert($keptAt instanceof \DateTimeImmutable && $until instanceof \DateTimeImmutable);

            return new KeptWord(
                (string) $row['id'],
                (string) $row['wake'],
                (string) $row['account'],
                (string) $row['initiative'],
                (string) $row['text'],
                $keptAt,
                $moment($row['ring_at']),
                null === $row['leaving'] ? null : (string) $row['leaving'],
                self::aboutOf($row['about']),
                $until,
                $moment($row['rung_at']),
                $moment($row['fell_at']),
                null === $row['fell'] ? null : (string) $row['fell'],
            );
        }, $query->fetchAllAssociative()));
    }

    /**
     * Ce dont parle un mot : une liste, ou une chaîne seule, écrite telle quelle ou en JSON.
     *
     * @return list<string>
     */
    private static function aboutOf(mixed $value): array
    {
        if (!\is_string($value)) {
            return [];
        }

        $about = json_decode($value, true);

        return \is_array($about) ? array_values(array_filter($about, \is_string(...))) : [\is_string($about) ? $about : $value];
    }
}
