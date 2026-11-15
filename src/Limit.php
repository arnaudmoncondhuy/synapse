<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Le plafond qui a arrêté un travail.
 */
enum Limit: string
{
    case Cost = 'cost';
    case Steps = 'steps';
    case Duration = 'duration';
}
