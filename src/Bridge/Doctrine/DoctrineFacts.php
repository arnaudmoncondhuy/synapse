<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Doctrine;

use ArnaudMoncondhuy\Synapse\Evidence;
use ArnaudMoncondhuy\Synapse\EvidenceKinds;
use ArnaudMoncondhuy\Synapse\Fact;
use ArnaudMoncondhuy\Synapse\FactCertainty;
use ArnaudMoncondhuy\Synapse\FactOrigin;
use ArnaudMoncondhuy\Synapse\Facts;
use ArnaudMoncondhuy\Synapse\FactStatus;
use ArnaudMoncondhuy\Synapse\MemoryScope;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\DBAL\Types\Types;

/**
 * Les faits en base, dans la table que décrit la correspondance Doctrine du paquet. Ranger un fait
 * remplace celui qui porte son identifiant ; rien ne s'efface. Les preuves se relisent avec le rang
 * que leur sorte a aujourd'hui ({@see EvidenceKinds::stored()}).
 */
final readonly class DoctrineFacts implements Facts
{
    public const string TABLE = 'synapse_fact';

    private const array COLUMNS = ['id', 'scope', 'account', 'subject', 'statement', 'reasoning', 'certainty', 'evidence', 'origin', 'status', 'author', 'created_at', 'updated_at', 'topic', 'closed_at', 'closed_why', 'replaced_by', 'replaces', 'held_by'];

    private const array TYPES = [
        'created_at' => Types::DATETIME_IMMUTABLE,
        'updated_at' => Types::DATETIME_IMMUTABLE,
        'closed_at' => Types::DATETIME_IMMUTABLE,
    ];

    public function __construct(
        private Connection $connection,
        private EvidenceKinds $kinds = new EvidenceKinds(),
    ) {
    }

    public function save(Fact $fact): void
    {
        $row = [
            'scope' => $fact->scope->value,
            'account' => $fact->account,
            'subject' => $fact->subject,
            'statement' => $fact->statement,
            'reasoning' => $fact->reasoning,
            'certainty' => $fact->certainty->value,
            'evidence' => json_encode(array_map(static fn (Evidence $proof): array => $proof->toArray(), $fact->evidence), \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR),
            'origin' => $fact->origin->value,
            'status' => $fact->status->value,
            'author' => $fact->author,
            'created_at' => self::local($fact->createdAt),
            'updated_at' => self::local($fact->updatedAt),
            'topic' => $fact->topic,
            'closed_at' => self::local($fact->closedAt),
            'closed_why' => $fact->closedWhy,
            'replaced_by' => $fact->replacedBy,
            'replaces' => json_encode($fact->replaces, \JSON_THROW_ON_ERROR),
            'held_by' => $fact->heldBy,
        ];

        $this->connection->transactional(static function (Connection $connection) use ($fact, $row): void {
            $known = false !== $connection->createQueryBuilder()->select('id')->from(self::TABLE)->where('id = :id')->setParameter('id', $fact->id)->fetchOne();

            if ($known) {
                $connection->update(self::TABLE, $row, ['id' => $fact->id], self::TYPES);
            } else {
                $connection->insert(self::TABLE, ['id' => $fact->id] + $row, self::TYPES);
            }
        });
    }

    public function get(string $id): ?Fact
    {
        $row = $this->select()->where('id = :id')->setParameter('id', strtolower($id))->fetchAssociative();

        return false === $row ? null : $this->fact($row);
    }

    public function ofAccount(string $account, bool $closedToo = false): array
    {
        $query = $this->select();
        $query->where($query->expr()->or(
            $query->expr()->and('scope = :person', 'account = :account'),
            $query->expr()->and('scope = :subjectScope', 'author = :account'),
        ))
            ->setParameter('person', MemoryScope::Person->value)
            ->setParameter('subjectScope', MemoryScope::Subject->value)
            ->setParameter('account', $account)
            ->orderBy('created_at', 'ASC')
            ->addOrderBy('id', 'ASC');

        if (!$closedToo) {
            $query->andWhere('closed_at IS NULL');
        }

        return $this->facts($query);
    }

    public function recall(?string $account, ?string $subject, int $limit): array
    {
        if (null === $account && null === $subject) {
            return [];
        }

        $query = $this->select();
        $either = [];

        if (null !== $account) {
            $either[] = $query->expr()->and('scope = :person', 'account = :account');
            $query->setParameter('person', MemoryScope::Person->value)->setParameter('account', $account);
        }

        if (null !== $subject) {
            $either[] = $query->expr()->and('scope = :subjectScope', 'subject = :subject');
            $query->setParameter('subjectScope', MemoryScope::Subject->value)->setParameter('subject', $subject);
        }

        return $this->facts($query
            ->where($query->expr()->or(...$either))
            ->andWhere('closed_at IS NULL')
            ->andWhere('status <> :rejected')
            ->setParameter('rejected', FactStatus::Rejected->value)
            ->orderBy('created_at', 'DESC')
            ->addOrderBy('id', 'DESC')
            ->setMaxResults(max(1, $limit)));
    }

    public function saying(string $statement, ?string $account, ?string $subject = null): ?Fact
    {
        $query = $this->connection->createQueryBuilder()
            ->select('id', 'statement', 'status')
            ->from(self::TABLE)
            ->where('closed_at IS NULL')
            ->orderBy('created_at', 'ASC')
            ->addOrderBy('id', 'ASC');

        if (null === $subject) {
            $query->andWhere('scope = :scope')->andWhere('account = :owner')->setParameter('scope', MemoryScope::Person->value)->setParameter('owner', (string) $account);
        } else {
            $query->andWhere('scope = :scope')->andWhere('subject = :owner')->setParameter('scope', MemoryScope::Subject->value)->setParameter('owner', $subject);
        }

        // Comparé ici plutôt qu'en SQL : la casse d'une lettre accentuée ne dépendra pas de la base.
        $plain = Fact::plain($statement);
        $first = null;

        foreach ($query->fetchAllAssociative() as $row) {
            if (Fact::plain((string) $row['statement']) !== $plain) {
                continue;
            }

            if (FactStatus::Rejected->value === $row['status']) {
                return $this->get((string) $row['id']);
            }

            $first ??= (string) $row['id'];
        }

        return null === $first ? null : $this->get($first);
    }

    private function select(): QueryBuilder
    {
        return $this->connection->createQueryBuilder()->select(...self::COLUMNS)->from(self::TABLE);
    }

    /**
     * @return list<Fact>
     */
    private function facts(QueryBuilder $query): array
    {
        return array_values(array_map($this->fact(...), $query->fetchAllAssociative()));
    }

    /**
     * @param array<string, mixed> $row
     */
    private function fact(array $row): Fact
    {
        $evidence = json_decode((string) $row['evidence'], true);
        $replaces = json_decode((string) $row['replaces'], true);

        return new Fact(
            (string) $row['id'],
            MemoryScope::from((string) $row['scope']),
            null === $row['account'] ? null : (string) $row['account'],
            null === $row['subject'] ? null : (string) $row['subject'],
            (string) $row['statement'],
            (string) $row['reasoning'],
            FactCertainty::tryFrom((string) $row['certainty']) ?? FactCertainty::Hypothesis,
            \is_array($evidence) ? array_values(array_map(fn (mixed $proof): Evidence => $this->kinds->stored(\is_array($proof) ? $proof : []), $evidence)) : [],
            FactOrigin::tryFrom((string) $row['origin']) ?? FactOrigin::Assistant,
            FactStatus::tryFrom((string) $row['status']) ?? FactStatus::Active,
            null === $row['author'] ? null : (string) $row['author'],
            $this->date($row['created_at']),
            $this->date($row['updated_at']),
            null === $row['topic'] ? null : (string) $row['topic'],
            null === $row['closed_at'] ? null : $this->date($row['closed_at']),
            null === $row['closed_why'] ? null : (string) $row['closed_why'],
            null === $row['replaced_by'] ? null : (string) $row['replaced_by'],
            \is_array($replaces) ? array_values(array_filter($replaces, 'is_string')) : [],
            null === $row['held_by'] ? null : (string) $row['held_by'],
        );
    }

    private function date(mixed $value): \DateTimeImmutable
    {
        $at = $this->connection->convertToPHPValue($value, Types::DATETIME_IMMUTABLE);
        \assert($at instanceof \DateTimeImmutable);

        return $at;
    }

    private static function local(?\DateTimeImmutable $at): ?\DateTimeImmutable
    {
        return $at?->setTimezone(new \DateTimeZone(date_default_timezone_get()));
    }
}
