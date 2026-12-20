<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Où en est une tâche que l'assistant a posée.
 */
enum ScheduledTaskState: string
{
    /** Elle attend son heure. */
    case Active = 'active';

    /** Posée pour une fois, elle est passée. */
    case Done = 'done';

    /** Quelqu'un l'a arrêtée. */
    case Stopped = 'stopped';

    public function label(): string
    {
        return match ($this) {
            self::Active => 'En cours',
            self::Done => 'Faite',
            self::Stopped => 'Arrêtée',
        };
    }
}
