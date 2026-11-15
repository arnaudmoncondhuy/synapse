<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Un travail a été lancé sans dire au nom de qui il agit.
 */
final class ActorRequired extends \RuntimeException
{
    public static function of(string $name): self
    {
        return new self(\sprintf('L\'agent « %s » n\'a pas de compte de service : dire au nom de qui le travail agit, ou déclarer « acts_as ».', $name));
    }
}
