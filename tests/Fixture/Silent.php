<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Fixture;

use Symfony\AI\Agent\Toolbox\Attribute\AsTool;
use Symfony\AI\Platform\Tool\ToolEffectHints;

/**
 * Deux outils qui taisent leur effet : l'un ne dit pas s'il lit ou s'il écrit, l'autre écrit sans
 * dire si son geste se rattrape.
 */
#[AsTool('shrug', 'Ne dit rien de son effet.', method: 'shrug')]
#[AsTool('scribble', 'Écrit, sans dire si cela se rattrape.', method: 'scribble', effectHints: new ToolEffectHints(readOnlyHint: false))]
final class Silent
{
    public function shrug(): string
    {
        return '';
    }

    public function scribble(): string
    {
        return '';
    }
}
