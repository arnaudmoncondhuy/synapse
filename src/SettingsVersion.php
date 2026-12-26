<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Une version des réglages : le document entier, qui l'a enregistré, quand, et pourquoi.
 *
 * Ses réglages ne changent plus une fois écrits. Revenir en arrière, c'est enregistrer à nouveau le
 * document d'une version passée : l'historique garde les deux.
 */
final class SettingsVersion
{
    /**
     * @param array<string, mixed> $document
     */
    public function __construct(
        public readonly string $id,
        public readonly \DateTimeImmutable $savedAt,
        public readonly string $author,
        public readonly ?string $note,
        public readonly array $document,
    ) {
    }

    public function settings(): Settings
    {
        return Settings::fromDocument($this->document);
    }
}
