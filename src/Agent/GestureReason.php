<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Agent;

/**
 * Pourquoi un appel d'outil attend l'accord de la personne.
 */
enum GestureReason: string
{
    /** La personne a réglé l'outil sur « Toujours demander ». */
    case Consent = 'consent';

    /** La réponse a lu un texte venu du dehors, et l'outil n'est pas en lecture seule. */
    case Outside = 'outside';

    /** La règle de départ, ou l'application par ses accords ({@see \ArnaudMoncondhuy\Synapse\Approvals}). */
    case Gesture = 'gesture';

    /** La réponse se répète : un outil qui n'est pas en lecture seule ne s'exécute pas. */
    case Rehearsal = 'rehearsal';
}
