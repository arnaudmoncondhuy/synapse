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
}
