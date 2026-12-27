<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Agent;

use ArnaudMoncondhuy\Synapse\ToldFailure;

/**
 * La page n'a pas été lue : l'adresse ou la question ne peut pas partir, le navigateur ne répond pas,
 * ou le site est introuvable.
 */
final class PageNotRead extends \RuntimeException implements ToldFailure
{
}
