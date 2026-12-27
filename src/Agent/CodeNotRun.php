<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Agent;

use ArnaudMoncondhuy\Synapse\ToldFailure;

/**
 * Le programme n'a pas été exécuté : le bac à sable ne répond pas, ou refuse la demande.
 */
final class CodeNotRun extends \RuntimeException implements ToldFailure
{
}
