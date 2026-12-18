<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Fixture\Tool;

use ArnaudMoncondhuy\Synapse\Tests\Fixture\RecordNotFound;
use ArnaudMoncondhuy\Synapse\ToolPermission;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;

/**
 * Un outil qui lève : une panne dont le message trahit la base quand on lui donne « panne », une
 * fiche introuvable dite à la personne sinon.
 */
#[ToolPermission(ToolPermission::ANYONE)]
#[AsTool('broken', 'Ouvre une fiche.')]
final class BrokenTool
{
    public function __invoke(string $name, int $year = 2026): string
    {
        if ('panne' === $name) {
            throw new \RuntimeException('SQLSTATE[42S02]: table secret_clients introuvable dans /var/www/app');
        }

        throw new RecordNotFound(\sprintf('aucune fiche ne s\'appelle « %s ».', $name));
    }
}
