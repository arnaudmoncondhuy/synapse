<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * D'où vient une note de l'assistant.
 */
enum MemoryOrigin: string
{
    /** Écrite à la main par la personne. */
    case Typed = 'typed';

    /** Proposée par l'assistant, et acceptée par la personne. */
    case Accepted = 'accepted';

    public function label(): string
    {
        return match ($this) {
            self::Typed => 'écrite par vous',
            self::Accepted => 'proposée par l\'assistant',
        };
    }
}
