<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Le travail demandé n'existe pas.
 */
final class UnknownRun extends \RuntimeException
{
    public static function of(string $name): self
    {
        return new self(\sprintf('Aucun travail ne porte l\'identifiant « %s ».', $name));
    }
}
