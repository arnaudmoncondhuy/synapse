<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Le journal d'un échange ou d'une tâche.
 *
 * Le sujet et le propriétaire sont des repères que l'application choisit et relit : le moteur
 * les garde sans les interpréter.
 */
final readonly class Thread
{
    public function __construct(
        public string $id,
        public string $agent,
        public ?string $subject,
        public ?string $owner,
        public \DateTimeImmutable $createdAt,
    ) {
    }
}
