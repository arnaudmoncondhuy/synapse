<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Demo;

use ArnaudMoncondhuy\Synapse\Capability;
use ArnaudMoncondhuy\Synapse\ChatOpening;
use ArnaudMoncondhuy\Synapse\ChatOpenings;
use ArnaudMoncondhuy\Synapse\ChatSetup;
use ArnaudMoncondhuy\Synapse\Conversation;
use ArnaudMoncondhuy\Synapse\Purpose;
use ArnaudMoncondhuy\Synapse\ToolPlaces;

/**
 * Une seule personne, qui peut parler de tout ; les outils des dossiers ne servent que sur une fiche.
 * Une discussion qui commence propose trois pistes.
 */
final readonly class DemoSetup implements ChatSetup, ChatOpenings
{
    public function __construct(
        private ToolPlaces $places,
    ) {
    }

    public function openings(?string $subject): array
    {
        return null === $subject
            ? [new ChatOpening('Ce que tu sais faire', 'Que peux-tu faire pour moi ici ?'), new ChatOpening('Lire un dossier', 'Lis la fiche du dossier 12 et résume-la.'), new ChatOpening('Classer un dossier', 'Classe le dossier 12, il est terminé.')]
            : [new ChatOpening('Résumer cette fiche', 'Résume cette fiche en trois lignes.'), new ChatOpening('Classer ce dossier', 'Classe ce dossier, il est terminé.')];
    }

    public function abilities(?string $subject): array
    {
        return null === $subject
            ? ['Lire et résumer la fiche d\'un dossier', 'Signaler ce qui lui manque pour vous aider']
            : ['Lire et résumer ce dossier', 'Le classer, avec votre accord'];
    }

    public function account(): string
    {
        return 'demo';
    }

    public function allows(?string $subject): bool
    {
        return true;
    }

    public function purpose(?string $subject): Purpose
    {
        return DemoPurpose::Chat;
    }

    public function instructions(Conversation $conversation): string
    {
        return 'Tu aides la personne à suivre ses dossiers.';
    }

    public function capabilities(Conversation $conversation): array
    {
        return [Capability::WebSearch];
    }

    public function tools(Conversation $conversation): ?array
    {
        return $this->places->in(null !== $conversation->subject && str_starts_with($conversation->subject, 'dossier:') ? 'dossier' : 'espace');
    }
}
