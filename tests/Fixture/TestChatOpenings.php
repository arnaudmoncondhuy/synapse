<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Fixture;

use ArnaudMoncondhuy\Synapse\ChatOpening;
use ArnaudMoncondhuy\Synapse\ChatOpenings;

/**
 * Deux pistes sur la page sans fiche, aucune ailleurs.
 */
final class TestChatOpenings implements ChatOpenings
{
    public function openings(?string $subject): array
    {
        return null === $subject ? [new ChatOpening('Mes rendez-vous', 'Quels sont mes rendez-vous de la semaine ?'), new ChatOpening('Un devis', 'Aide-moi à préparer un devis.')] : [];
    }
}
