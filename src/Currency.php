<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Une monnaie de facture : celle dans laquelle un fournisseur publie ses prix et facture.
 */
enum Currency: string
{
    case Usd = 'USD';
    case Eur = 'EUR';
}
