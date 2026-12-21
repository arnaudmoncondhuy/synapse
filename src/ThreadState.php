<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Les fils où chercher des messages : ceux qui sont hors de la corbeille, ceux qui y sont, ou tous.
 */
enum ThreadState
{
    case Kept;
    case Trashed;
    case Any;

    public function admits(Conversation $conversation): bool
    {
        return match ($this) {
            self::Kept => null === $conversation->trashedAt,
            self::Trashed => null !== $conversation->trashedAt,
            self::Any => true,
        };
    }
}
