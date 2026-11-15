<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Combien un modèle réfléchit avant de répondre.
 *
 * Trois niveaux, les mêmes pour tous les modèles : chaque famille de modèles a sa façon de les
 * entendre, que dit son {@see ThinkingDialect}. Plus de réflexion coûte plus cher et répond
 * moins vite ; elle se paie au prix de ce que le modèle écrit.
 */
enum Thinking: string
{
    case Low = 'low';
    case Medium = 'medium';
    case High = 'high';
}
