<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Demo;

use ArnaudMoncondhuy\Synapse\ChatSetup;
use ArnaudMoncondhuy\Synapse\Conversation;
use ArnaudMoncondhuy\Synapse\Purpose;
use ArnaudMoncondhuy\Synapse\ToolPlaces;

/**
 * Une seule personne, qui peut parler de tout ; les outils des dossiers ne servent que sur une fiche.
 */
final readonly class DemoSetup implements ChatSetup
{
    public function __construct(
        private ToolPlaces $places,
    ) {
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
        return [];
    }

    public function tools(Conversation $conversation): ?array
    {
        return $this->places->in(null !== $conversation->subject && str_starts_with($conversation->subject, 'dossier:') ? 'dossier' : 'espace');
    }
}
