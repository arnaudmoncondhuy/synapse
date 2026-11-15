<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Engine;

/**
 * Entre quels fils un agent partage ses notes.
 */
enum MemoryScope: string
{
    /** Tous les fils de l'agent. */
    case Agent = 'agent';

    /** Les fils d'un même propriétaire. */
    case Owner = 'owner';

    /** Les fils d'un même sujet. */
    case Subject = 'subject';
}
