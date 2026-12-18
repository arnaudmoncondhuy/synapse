<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Ce qu'un appel peut demander au fournisseur de faire lui-même, sans outil de l'application.
 */
enum Capability: string
{
    /** Chercher sur internet ; chaque recherche se paie à part. */
    case WebSearch = 'web_search';

    /** Lire une page web dont l'adresse figure dans la demande. */
    case PageReading = 'page_reading';

    /** Rendre une image, et pas seulement du texte. */
    case ImageOutput = 'image_output';

    /** Rendre de la voix : le texte de la demande, lu à voix haute. */
    case SpeechOutput = 'speech_output';
}
