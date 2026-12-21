<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Le genre de modèle qu'un usage demande, sans le nommer.
 *
 * Le code dit « léger » ou « fort » ; la configuration dit quel modèle tient ce rôle, et avec
 * quel niveau de réflexion. Changer de modèle ne touche donc aucune ligne de code.
 */
enum Role: string
{
    /** Rapide et peu cher : trier, résumer, classer. */
    case Light = 'light';

    /** L'ordinaire : répondre, lire un document, rédiger. */
    case Standard = 'standard';

    /** Le plus capable : raisonner longtemps, enchaîner les outils. */
    case Strong = 'strong';

    /** Dessiner : un modèle qui rend des images. */
    case Image = 'image';

    /** Parler : un modèle qui lit un texte à voix haute. */
    case Voice = 'voice';

    /** Rendre des empreintes : la suite de nombres qui dit le sens d'un texte, pour chercher par le sens. */
    case Embedding = 'embedding';
}
