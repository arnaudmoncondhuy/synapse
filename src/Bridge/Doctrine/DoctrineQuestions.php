<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Doctrine;

use ArnaudMoncondhuy\Synapse\Question;
use ArnaudMoncondhuy\Synapse\QuestionClosing;
use ArnaudMoncondhuy\Synapse\Questions;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\DBAL\Types\Types;

/**
 * Les questions laissées aux personnes en base, dans la table que décrit la correspondance
 * Doctrine du paquet. Fermer est une seule mise à jour conditionnelle : de deux fermetures qui se
 * croisent, une seule passe.
 */
final readonly class DoctrineQuestions implements Questions
{
    public const string TABLE = 'synapse_question';

    /** Un identifiant qui n'est pas un UUID ne désigne aucune question : PostgreSQL le refuserait. */
    private const string UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

    private const array COLUMNS = ['id', 'account', 'text', 'asked_at', 'choices', 'subject', 'reason', 'later_until', 'answer', 'closed_at', 'closed_as', 'closed_why'];

    public function __construct(
        private Connection $connection,
    ) {
    }

    public function add(Question $question): void
    {
        $this->connection->insert(self::TABLE, [
            'id' => $question->id,
            'account' => $question->account,
            'text' => $question->text,
            'asked_at' => self::local($question->askedAt),
            'choices' => $question->choices,
            'subject' => $question->subject,
            'reason' => $question->reason,
            'later_until' => self::local($question->laterUntil),
            'answer' => $question->answer,
            'closed_at' => self::local($question->closedAt),
            'closed_as' => $question->closedAs?->value,
            'closed_why' => $question->closedWhy,
        ], [
            'asked_at' => Types::DATETIME_IMMUTABLE,
            'choices' => Types::JSON,
            'later_until' => Types::DATETIME_IMMUTABLE,
            'closed_at' => Types::DATETIME_IMMUTABLE,
        ]);
    }

    public function get(string $id): ?Question
    {
        if (1 !== preg_match(self::UUID, $id)) {
            return null;
        }

        $row = $this->select()->where('id = :id')->setParameter('id', $id)->fetchAssociative();

        return false === $row ? null : $this->question($row);
    }

    public function open(string $account): array
    {
        return $this->questions($this->select()
            ->where('account = :account')
            ->andWhere('closed_at IS NULL')
            ->setParameter('account', $account)
            ->orderBy('asked_at', 'ASC')
            ->addOrderBy('id', 'ASC'));
    }

    public function latest(string $account, int $limit): array
    {
        return $this->questions($this->select()
            ->where('account = :account')
            ->setParameter('account', $account)
            ->orderBy('asked_at', 'DESC')
            ->addOrderBy('id', 'DESC')
            ->setMaxResults(max(1, $limit)));
    }

    public function postpone(string $id, \DateTimeImmutable $until): bool
    {
        return 1 === preg_match(self::UUID, $id) && 1 === (int) $this->connection->executeStatement(
            'UPDATE '.self::TABLE.' SET later_until = :until WHERE id = :id AND closed_at IS NULL',
            ['until' => self::local($until), 'id' => $id],
            ['until' => Types::DATETIME_IMMUTABLE],
        );
    }

    public function close(string $id, QuestionClosing $as, \DateTimeImmutable $at, ?string $answer = null, ?string $why = null): bool
    {
        return 1 === preg_match(self::UUID, $id) && 1 === (int) $this->connection->executeStatement(
            'UPDATE '.self::TABLE.' SET closed_at = :at, closed_as = :as, answer = :answer, closed_why = :why WHERE id = :id AND closed_at IS NULL',
            ['at' => self::local($at), 'as' => $as->value, 'answer' => $answer, 'why' => $why, 'id' => $id],
            ['at' => Types::DATETIME_IMMUTABLE],
        );
    }

    public function expire(\DateTimeImmutable $askedBefore, \DateTimeImmutable $at): int
    {
        return (int) $this->connection->executeStatement(
            'UPDATE '.self::TABLE.' SET closed_at = :at, closed_as = :as WHERE closed_at IS NULL AND asked_at < :before',
            ['at' => self::local($at), 'as' => QuestionClosing::Expired->value, 'before' => self::local($askedBefore)],
            ['at' => Types::DATETIME_IMMUTABLE, 'before' => Types::DATETIME_IMMUTABLE],
        );
    }

    private function select(): QueryBuilder
    {
        return $this->connection->createQueryBuilder()->select(...self::COLUMNS)->from(self::TABLE);
    }

    /**
     * @return list<Question>
     */
    private function questions(QueryBuilder $query): array
    {
        return array_values(array_map($this->question(...), $query->fetchAllAssociative()));
    }

    /**
     * @param array<string, mixed> $row
     */
    private function question(array $row): Question
    {
        $asked = $this->date($row['asked_at']);
        \assert($asked instanceof \DateTimeImmutable);
        $choices = $this->connection->convertToPHPValue($row['choices'], Types::JSON);

        return new Question(
            (string) $row['id'],
            (string) $row['account'],
            (string) $row['text'],
            $asked,
            \is_array($choices) ? array_values(array_map(strval(...), array_filter($choices, \is_string(...)))) : [],
            null === $row['subject'] ? null : (string) $row['subject'],
            null === $row['reason'] ? null : (string) $row['reason'],
            $this->date($row['later_until']),
            null === $row['answer'] ? null : (string) $row['answer'],
            $this->date($row['closed_at']),
            null === $row['closed_as'] ? null : QuestionClosing::tryFrom((string) $row['closed_as']),
            null === $row['closed_why'] ? null : (string) $row['closed_why'],
        );
    }

    private function date(mixed $value): ?\DateTimeImmutable
    {
        $date = null === $value ? null : $this->connection->convertToPHPValue($value, Types::DATETIME_IMMUTABLE);

        return $date instanceof \DateTimeImmutable ? $date : null;
    }

    /**
     * Un moment dans le fuseau de PHP, celui dans lequel la base le relira.
     */
    private static function local(?\DateTimeImmutable $at): ?\DateTimeImmutable
    {
        return $at?->setTimezone(new \DateTimeZone(date_default_timezone_get()));
    }
}
