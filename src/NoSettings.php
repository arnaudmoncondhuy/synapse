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
        return new self(\sprintf('Les réglages ne disent pas quel modèle tient le rôle « %s », que demande l\'usage « %s ».', $role->value, $purpose->value));
    }
}
