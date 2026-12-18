<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Fixture;

use ArnaudMoncondhuy\Synapse\ChatOpening;
use ArnaudMoncondhuy\Synapse\ChatOpenings;

/**
 * Deux pistes et ce que l'assistant sait faire sur la page sans fiche, rien ailleurs.
 */
final class TestChatOpenings implements ChatOpenings
{
    public function openings(?string $subject): array
    {
        return null === $subject ? [new ChatOpening('Mes rendez-vous', 'Quels sont mes rendez-vous de la semaine ?'), new ChatOpening('Un devis', 'Aide-moi à préparer un devis.')] : [];
    }

    public function abilities(?string $subject): array
    {
        return null === $subject ? ['Lire votre agenda', 'Préparer un devis'] : [];
    }
}
