<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Fixture;

use Symfony\AI\Platform\Result\BaseResult;

/**
 * La place d'une réponse qui n'arrivera pas : le faux modèle lève une coupure à cet endroit.
 */
final class Outage extends BaseResult
{
    public function getContent(): null
    {
        return null;
    }
}
