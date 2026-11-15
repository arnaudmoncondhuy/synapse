<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Aucun agent ne porte ce nom.
 */
final class UnknownAgent extends \RuntimeException
{
    public static function of(string $name): self
    {
        return new self(\sprintf('Aucun agent ne s\'appelle « %s ».', $name));
    }
}
