<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Combien un modèle réfléchit avant de répondre.
 *
 * Trois niveaux, les mêmes pour tous les modèles : chaque famille de modèles les traduit dans
 * ses propres réglages. Plus de réflexion coûte plus cher et répond moins vite.
 */
enum Thinking: string
{
    case Low = 'low';
    case Medium = 'medium';
    case High = 'high';
}
