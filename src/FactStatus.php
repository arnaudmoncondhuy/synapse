<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Où en est un fait aux yeux de la personne : retenu sans son avis, confirmé par elle, ou écarté
 * par elle. Un fait écarté se garde, pour ne pas être retenu une seconde fois.
 */
enum FactStatus: string
{
    case Active = 'active';
    case Confirmed = 'confirmed';
    case Rejected = 'rejected';
}
