<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Ce que deviendront des empreintes : les morceaux d'un fonds où l'on cherchera, ou une recherche
 * dans ce fonds. Un modèle d'empreintes range mieux les deux quand on lui dit lequel il reçoit ;
 * c'est au fournisseur de le lui dire dans ses propres mots.
 */
enum EmbeddingTask: string
{
    /** Un morceau à ranger, qui peut porter un titre. */
    case Document = 'document';

    /** Ce qu'une personne cherche. */
    case Query = 'query';
}
