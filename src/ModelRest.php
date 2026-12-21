<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Où en est un modèle qui échoue de suite par la faute de son fournisseur : combien d'échecs, le
 * dernier et sa raison, et jusqu'à quand il est mis de côté.
 */
final readonly class ModelRest
{
    /**
     * @param string                  $model le modèle, sous son nom dans les réglages
     * @param \DateTimeImmutable|null $until la fin de sa pause ; nul tant qu'il n'est pas mis de côté
     */
    public function __construct(
        public string $model,
        public int $failures,
        public ProviderFailure $reason,
        public \DateTimeImmutable $lastFailedAt,
        public ?\DateTimeImmutable $until = null,
    ) {
    }

    /**
     * Mis de côté à ce moment : sa pause court encore.
     */
    public function restsAt(\DateTimeImmutable $moment): bool
    {
        return null !== $this->until && $this->until > $moment;
    }
}
