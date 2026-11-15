<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Le plafond du jour d'un agent est atteint : aucun travail de plus aujourd'hui.
 */
final class DailyCeilingReached extends \RuntimeException
{
    public static function of(string $name): self
    {
        return new self(\sprintf('L\'agent « %s » a atteint son plafond du jour : aucun travail de plus ne sera lancé aujourd\'hui.', $name));
    }
}
