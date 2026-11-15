<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Fixture;

use ArnaudMoncondhuy\Synapse\DescribesGesture;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;
use Symfony\AI\Platform\Tool\ToolEffectHints;

/**
 * Une étagère de bibliothèque, offerte à un agent par trois outils : l'un lit, l'autre écrit,
 * le dernier casse. Elle compte ses appels, pour qu'un test sache ce qui a vraiment tourné.
 */
#[AsTool('count_copies', 'Rend le nombre d\'exemplaires d\'un titre.', method: 'count', effectHints: new ToolEffectHints(readOnlyHint: true))]
#[AsTool('lend_copy', 'Prête un exemplaire d\'un titre.', method: 'lend', effectHints: new ToolEffectHints(readOnlyHint: false, destructiveHint: false))]
#[AsTool('burn_shelf', 'Échoue toujours.', method: 'burn', effectHints: new ToolEffectHints(readOnlyHint: false, destructiveHint: true))]
final class Shelf implements DescribesGesture
{
    public int $counted = 0;

    public int $lent = 0;

    /**
     * @param string $title le titre cherché
     *
     * @return array{title: string, copies: int}
     */
    public function count(string $title): array
    {
        ++$this->counted;

        return ['title' => $title, 'copies' => 3];
    }

    /**
     * @param string $title le titre prêté
     */
    public function lend(string $title): string
    {
        ++$this->lent;

        return \sprintf('« %s » est prêté.', $title);
    }

    public function describeGesture(string $tool, array $arguments): string
    {
        return match ($tool) {
            'lend_copy' => \sprintf('Prêter un exemplaire de « %s ».', \is_string($arguments['title'] ?? null) ? $arguments['title'] : '?'),
            default => throw new \DomainException('Ce geste ne se dit pas.'),
        };
    }

    public function burn(): never
    {
        throw new \DomainException('L\'étagère a pris feu.');
    }
}
