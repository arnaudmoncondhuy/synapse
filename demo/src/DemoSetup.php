<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Demo;

use ArnaudMoncondhuy\Synapse\ChatSetup;
use ArnaudMoncondhuy\Synapse\Conversation;
use ArnaudMoncondhuy\Synapse\Purpose;

/**
 * Une seule personne, qui peut parler de tout.
 */
final class DemoSetup implements ChatSetup
{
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
        return null;
    }
}
