<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Un appel demande au fournisseur ce que la famille de son modèle ne sait pas faire. Il n'est pas
 * parti, et ne s'est donc pas payé.
 */
final class UnsupportedCapability extends \LogicException
{
    public static function of(Capability $capability, string $model): self
    {
        return new self(\sprintf('Le modèle « %s » ne sait pas faire « %s » chez son fournisseur : choisir pour ce rôle un modèle qui le sait, ou ne pas le demander.', $model, $capability->value));
    }
}
