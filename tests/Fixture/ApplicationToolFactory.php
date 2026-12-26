<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Fixture;

use Symfony\AI\Agent\Toolbox\ToolFactory\ReflectionToolFactory;
use Symfony\AI\Agent\Toolbox\ToolFactoryInterface;
use Symfony\AI\Platform\Contract\JsonSchema\Describer\Describer;
use Symfony\AI\Platform\Contract\JsonSchema\Describer\MethodDescriber;
use Symfony\AI\Platform\Contract\JsonSchema\Describer\SchemaAttributeDescriber;
use Symfony\AI\Platform\Contract\JsonSchema\Describer\TypeInfoDescriber;
use Symfony\AI\Platform\Contract\JsonSchema\Factory;

/**
 * La fabrique d'outils que `symfony/ai-bundle` range sous `ai.tool_factory`, avec les fournisseurs
 * de schéma de l'application.
 */
final class ApplicationToolFactory implements ToolFactoryInterface
{
    public function getTool(object|string $reference): iterable
    {
        return new ReflectionToolFactory(new Factory(new Describer([
            new TypeInfoDescriber(),
            new MethodDescriber(),
            new SchemaAttributeDescriber([WorkshopSkills::class => new WorkshopSkills()]),
        ])))->getTool($reference);
    }
}
