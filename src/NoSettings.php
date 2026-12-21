<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Un appel ne peut pas partir : les réglages manquent, ou ne disent pas quel modèle tient le rôle
 * qu'il demande. Il n'est pas parti, et ne s'est donc pas payé.
 */
final class NoSettings extends \RuntimeException
{
    public static function yet(): self
    {
        return new self('Aucun réglage de l\'IA n\'est encore enregistré : en importer avec la commande synapse:settings:import.');
    }

    public static function forRole(Role $role, Purpose $purpose): self
    {
        return new self(\sprintf('Les réglages ne disent pas quel modèle tient le préréglage « %s », que demande l\'usage « %s ».', $role->value, $purpose->value));
    }

    public static function noRouteLeft(Role $role, Purpose $purpose, DataZone $zone): self
    {
        return new self(\sprintf(
            'Aucun modèle du préréglage « %s » ne peut servir l\'usage « %s » : ils sont retirés par leur fournisseur%s.',
            $role->value,
            $purpose->value,
            DataZone::Europe === $zone ? ', ou servis hors d\'Europe alors que cet usage y garde ses données' : '',
        ));
    }
}
