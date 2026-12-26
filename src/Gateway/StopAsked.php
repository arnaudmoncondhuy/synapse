<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Gateway;

/**
 * La personne a demandé l'arrêt de sa réponse pendant qu'un appel attendait : il ne repart pas.
 *
 * @internal
 */
final class StopAsked extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('La personne a demandé l\'arrêt de la réponse : l\'appel qui attendait ne repart pas.');
    }
}
