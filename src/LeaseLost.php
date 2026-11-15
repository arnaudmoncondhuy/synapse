<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Un autre programme a repris le travail : celui-ci doit s'arrêter sans rien écrire de plus.
 */
final class LeaseLost extends \RuntimeException
{
    public static function of(string $name): self
    {
        return new self(\sprintf('Le travail « %s » a été repris par un autre programme.', $name));
    }
}
