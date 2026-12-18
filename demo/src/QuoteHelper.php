<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Demo;

use ArnaudMoncondhuy\Synapse\Helper;
use ArnaudMoncondhuy\Synapse\Purpose;

/**
 * L'aide qui prépare les devis de l'atelier : l'assistant lui confie une réparation, il en lit la
 * fiche et rend un devis ligne par ligne.
 */
final readonly class QuoteHelper implements Helper
{
    public function name(): string
    {
        return 'devis';
    }

    public function description(): string
    {
        return 'Prépare le devis d\'une réparation, ligne par ligne, à partir de sa fiche.';
    }

    public function purpose(): Purpose
    {
        return DemoPurpose::Chat;
    }

    public function instructions(): string
    {
        return 'Tu prépares les devis de '.Workshop::NAME.'. Lis la fiche de la réparation, puis rends un devis en tableau : pièces, main-d\'œuvre à 48 € de l\'heure, déplacement forfaitaire de 25 €, total TTC. N\'invente aucun prix de pièce : reprends celui de la fiche, ou écris « à confirmer ».';
    }

    public function tools(): array
    {
        return ['look_up_record'];
    }
}
