<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Un travail est encore en cours sur ce fil.
 */
final class ThreadIsBusy extends \RuntimeException
{
    public static function of(string $name): self
    {
        return new self(\sprintf('Le fil « %s » a encore un travail en cours : le mener à son terme avant d\'en lancer un autre.', $name));
    }
}
