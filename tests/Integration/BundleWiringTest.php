<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Integration;

use ArnaudMoncondhuy\Synapse\SynapseBundle;
use ArnaudMoncondhuy\Synapse\Tests\Kernel\SynapseTestKernel;
use PHPUnit\Framework\TestCase;

/**
 * Le moteur éprouvé branché, dans un vrai noyau.
 */
final class BundleWiringTest extends TestCase
{
    public function testTheBundleIsRegisteredInARealKernel(): void
    {
        $kernel = new SynapseTestKernel();
        $kernel->boot();

        try {
            self::assertInstanceOf(SynapseBundle::class, $kernel->getBundle('SynapseBundle'));
        } finally {
            $kernel->shutdown();
        }
    }
}
