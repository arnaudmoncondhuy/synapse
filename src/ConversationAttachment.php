<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Un fichier qu'une personne a joint à un message, rangé à part du message.
 *
 * Il se désigne par son message et par sa place parmi les parties de ce message, à partir de 0.
 */
final readonly class ConversationAttachment
{
    /**
     * @param string $format le type du fichier, par exemple « image/png »
     * @param string $bytes  le contenu du fichier
     */
    public function __construct(
        public string $conversation,
        public string $message,
        public int $place,
        public string $name,
        public string $format,
        public string $bytes,
    ) {
    }

    public function image(): bool
    {
        return str_starts_with($this->format, 'image/');
    }
}
