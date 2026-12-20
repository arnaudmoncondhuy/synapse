<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Ce qui lance une tâche : l'horloge, ou quelque chose qui arrive.
 */
enum TriggerKind: string
{
    /** Une heure qui revient : une expression cron ou un intervalle. */
    case Clock = 'clock';

    /** Quelque chose qui arrive dans l'application : un message, un geste de la personne. */
    case Event = 'event';

    public function label(): string
    {
        return match ($this) {
            self::Clock => 'Horloge',
            self::Event => 'Événement',
        };
    }
}
