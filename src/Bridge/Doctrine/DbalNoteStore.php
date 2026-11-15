<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Doctrine;

use ArnaudMoncondhuy\Synapse\Note;
use ArnaudMoncondhuy\Synapse\NoteStore;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Name\Identifier;
use Doctrine\DBAL\Schema\Name\UnqualifiedName;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;

/**
 * Les carnets de notes des agents, dans une table de la base de l'application.
 */
final readonly class DbalNoteStore implements NoteStore
{
    private const string NOTES = 'synapse_notes';

    public function __construct(
        private Connection $connection,
    ) {
    }

    public function notes(string $notebook): array
    {
        $rows = $this->connection->fetchAllAssociative('SELECT * FROM '.self::NOTES.' WHERE notebook = ? ORDER BY name', [$notebook]);

        return array_map($this->toNote(...), $rows);
    }

    public function note(string $notebook, string $name): ?Note
    {
        $row = $this->connection->fetchAssociative('SELECT * FROM '.self::NOTES.' WHERE notebook = ? AND name = ?', [$notebook, $name]);

        return false === $row ? null : $this->toNote($row);
    }

    public function write(string $notebook, Note $note): void
    {
        $this->connection->transactional(function () use ($notebook, $note): void {
            $this->connection->delete(self::NOTES, ['notebook' => $notebook, 'name' => $note->name]);
            $this->connection->insert(self::NOTES, [
                'notebook' => $notebook,
                'name' => $note->name,
                'summary' => $note->summary,
                'text' => $note->text,
                'written_at' => $note->writtenAt,
            ], ['written_at' => Types::DATETIME_IMMUTABLE]);
        });
    }

    public function remove(string $notebook, string $name): void
    {
        $this->connection->delete(self::NOTES, ['notebook' => $notebook, 'name' => $name]);
    }

    /**
     * Ajoute la table des notes à un schéma qui ne la porte pas encore.
     */
    public function configureSchema(Schema $schema): Schema
    {
        if ($schema->hasTable(self::NOTES)) {
            return $schema;
        }

        return $schema->edit()
            ->addTable(Table::editor()
                ->setUnquotedName(self::NOTES)
                ->addColumn(Column::editor()->setUnquotedName('notebook')->setTypeName(Types::STRING)->setLength(190)->create())
                ->addColumn(Column::editor()->setUnquotedName('name')->setTypeName(Types::STRING)->setLength(64)->create())
                ->addColumn(Column::editor()->setUnquotedName('summary')->setTypeName(Types::STRING)->setLength(255)->create())
                ->addColumn(Column::editor()->setUnquotedName('text')->setTypeName(Types::TEXT)->create())
                ->addColumn(Column::editor()->setUnquotedName('written_at')->setTypeName(Types::DATETIME_IMMUTABLE)->create())
                ->addPrimaryKeyConstraint(new PrimaryKeyConstraint(null, [new UnqualifiedName(Identifier::unquoted('notebook')), new UnqualifiedName(Identifier::unquoted('name'))], true))
                ->create())
            ->create();
    }

    /**
     * @param array<string, mixed> $row
     */
    private function toNote(array $row): Note
    {
        $writtenAt = $this->connection->convertToPHPValue($row['written_at'], Types::DATETIME_IMMUTABLE);

        return new Note(
            \is_scalar($row['name']) ? (string) $row['name'] : '',
            \is_scalar($row['summary']) ? (string) $row['summary'] : '',
            \is_scalar($row['text']) ? (string) $row['text'] : '',
            $writtenAt instanceof \DateTimeImmutable ? $writtenAt : throw new \LogicException('Une note sans date ne peut pas exister.'),
        );
    }
}
