<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit\DependencyInjection;

use ArnaudMoncondhuy\Synapse\DependencyInjection\RefuseToolsWithoutPermissionPass;
use ArnaudMoncondhuy\Synapse\SynapseBundle;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\Tool\LookUpTool;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\Tool\UndeclaredTool;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\ContainerBuilder;

final class RefuseToolsWithoutPermissionPassTest extends TestCase
{
    public function testAToolThatDoesNotSayWhoMayUseItStopsTheApplication(): void
    {
        $container = self::container([]);

        try {
            new RefuseToolsWithoutPermissionPass(SynapseBundle::TOOL_TAG)->process($container);
            self::fail('L\'application ne doit pas démarrer.');
        } catch (InvalidConfigurationException $refusal) {
            self::assertStringContainsString('L\'outil undeclared', $refusal->getMessage());
            self::assertStringNotContainsString('look_up', $refusal->getMessage(), 'l\'outil ouvert à tous l\'a dit');
        }
    }

    public function testAToolGivenItsPermissionByTheConfigurationStarts(): void
    {
        $container = self::container(['undeclared' => 'ROLE_ADMIN']);

        new RefuseToolsWithoutPermissionPass(SynapseBundle::TOOL_TAG)->process($container);

        $this->addToAssertionCount(1);
    }

    public function testAnApplicationThatChecksRightsItselfIsNotAsked(): void
    {
        $container = self::container(null);

        new RefuseToolsWithoutPermissionPass(SynapseBundle::TOOL_TAG)->process($container);

        $this->addToAssertionCount(1);
    }

    /**
     * @param array<string, string>|null $permissions nul quand l'application branche son propre service de droits
     */
    private static function container(?array $permissions): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->register('look_up', LookUpTool::class)->addTag(SynapseBundle::TOOL_TAG);
        $container->register('undeclared', UndeclaredTool::class)->addTag(SynapseBundle::TOOL_TAG);

        if (null !== $permissions) {
            $container->setParameter(RefuseToolsWithoutPermissionPass::PARAMETER, $permissions);
        }

        return $container;
    }
}
