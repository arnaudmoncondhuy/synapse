<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Le compte au nom duquel un travail devait agir n'existe pas.
 */
final class UnknownActor extends \RuntimeException
{
    public static function of(string $name): self
    {
        return new self(\sprintf('Aucun compte ne porte l\'identifiant « %s » : le travail ne peut agir au nom de personne.', $name));
    }
}
