<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Le fil n'a rien à reprendre.
 */
final class NothingToResume extends \RuntimeException
{
    public static function of(string $name): self
    {
        return new self(\sprintf('Le fil « %s » n\'a rien à reprendre : son dernier travail n\'a été arrêté ni par un plafond ni par une panne.', $name));
    }
}
