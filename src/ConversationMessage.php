<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Un message d'une conversation, à sa place dans le fil.
 *
 * Son contenu est la forme écrite du message : du texte, des pièces jointes, les outils que
 * l'assistant appelle ou ce qu'un outil lui répond. Elle se garde telle quelle et se relit pour
 * reconstruire la conversation.
 */
final readonly class ConversationMessage
{
    /** Les parties d'un message qui sont des fichiers, et portent leur contenu dans « data ». */
    public const array FILES = ['image', 'document', 'audio', 'file'];

    /**
     * @param int                  $position la place du message dans le fil, à partir de 0
     * @param array<string, mixed> $content
     */
    public function __construct(
        public string $id,
        public string $conversation,
        public int $position,
        public MessageRole $role,
        public array $content,
        public \DateTimeImmutable $createdAt,
    ) {
        if ($position < 0) {
            throw new \InvalidArgumentException('La place d\'un message dans le fil commence à 0.');
        }
    }

    /**
     * Les parties du message, à leur place : celle qui désigne ses pièces jointes.
     *
     * @return list<array<mixed>>
     */
    public function parts(): array
    {
        $parts = $this->content['parts'] ?? [];

        return \is_array($parts) ? array_values(array_filter($parts, \is_array(...))) : [];
    }

    /**
     * Les fichiers que la personne a joints, par leur place parmi les parties du message.
     *
     * @return array<int, array<mixed>>
     */
    public function files(): array
    {
        if (MessageRole::User !== $this->role) {
            return [];
        }

        return array_filter($this->parts(), static fn (array $part): bool => \in_array($part['type'] ?? null, self::FILES, true));
    }

    /**
     * Le même message, avec ces parties à la place des siennes.
     *
     * @param list<array<mixed>> $parts
     */
    public function withParts(array $parts): self
    {
        return new self($this->id, $this->conversation, $this->position, $this->role, ['parts' => $parts] + $this->content, $this->createdAt);
    }
}
