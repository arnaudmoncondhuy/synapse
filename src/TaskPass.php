<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Un passage d'une tâche horloge déclarée que le paquet a fait passer par son exécutant : la tâche,
 * l'heure prévue, quand il a commencé et s'il a réussi.
 */
final readonly class TaskPass
{
    /**
     * @param bool|null $succeeded nul tant qu'il n'est pas fini
     */
    public function __construct(
        public string $id,
        public string $task,
        public \DateTimeImmutable $slot,
        public \DateTimeImmutable $at,
        public ?bool $succeeded = null,
    ) {
    }
}
