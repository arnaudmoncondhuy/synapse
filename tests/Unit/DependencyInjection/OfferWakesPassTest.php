<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit\DependencyInjection;

use ArnaudMoncondhuy\Synapse\DependencyInjection\OfferWakesPass;
use ArnaudMoncondhuy\Synapse\Feature;
use ArnaudMoncondhuy\Synapse\Features;
use ArnaudMoncondhuy\Synapse\SynapseBundle;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

/**
 * La fonction « Les réveils » n'est offerte qu'à une application qui déclare un réveil, simple ou à
 * deux étages.
 */
final class OfferWakesPassTest extends TestCase
{
    public function testTheWakesAreOfferedOnlyToAnApplicationThatDeclaresASimpleOrATwoStageWake(): void
    {
        self::assertNotContains(Feature::Wakes, self::offered(null));
        self::assertContains(Feature::Wakes, self::offered(SynapseBundle::WAKE_TAG));
        self::assertContains(Feature::Wakes, self::offered(SynapseBundle::TWO_STAGE_WAKE_TAG));
    }

    /**
     * @return array<mixed>
     */
    private static function offered(?string $tag): array
    {
        $container = new ContainerBuilder();
        $container->setDefinition(Features::class, new Definition(Features::class, [null, null, [Feature::Wakes, Feature::Memory]]));

        if (null !== $tag) {
            $container->setDefinition('reveil', new Definition(\stdClass::class))->addTag($tag);
        }

        new OfferWakesPass(SynapseBundle::WAKE_TAG, SynapseBundle::TWO_STAGE_WAKE_TAG)->process($container);
        $offered = $container->getDefinition(Features::class)->getArgument(2);

        return \is_array($offered) ? $offered : [];
    }
}
