<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Fixture;

use Symfony\AI\Platform\Contract\JsonSchema\Provider\SchemaProviderInterface;

/**
 * Les choix d'un champ d'outil que seule l'application connaît.
 */
final class WorkshopSkills implements SchemaProviderInterface
{
    public function getSchemaFragment(array $context = []): array
    {
        return ['enum' => ['soudure', 'horlogerie']];
    }
}
