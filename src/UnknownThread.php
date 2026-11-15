<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Le fil demandé n'existe pas.
 */
final class UnknownThread extends \RuntimeException
{
    public static function of(string $name): self
    {
        return new self(\sprintf('Aucun fil ne porte l\'identifiant « %s ».', $name));
    }
}
