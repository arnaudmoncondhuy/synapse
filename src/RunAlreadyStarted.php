<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Un travail du même agent porte déjà cette clé : le même événement a été reçu deux fois.
 */
final class RunAlreadyStarted extends \RuntimeException
{
    public static function of(string $agent, string $key): self
    {
        return new self(\sprintf('L\'agent « %s » a déjà lancé un travail sous la clé « %s ».', $agent, $key));
    }
}
