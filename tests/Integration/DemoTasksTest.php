<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Integration;

use ArnaudMoncondhuy\Synapse\Demo\DemoKernel;
use ArnaudMoncondhuy\Synapse\Demo\DemoTasks;
use ArnaudMoncondhuy\Synapse\Trigger;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Routing\RouterInterface;

/**
 * Les déclencheurs de la démonstration, qui servent d'exemple aux applications.
 */
final class DemoTasksTest extends TestCase
{
    public function testEachTriggerCarriesTheNameTheLogWritesAndATitleThatFitsTheMap(): void
    {
        $kernel = new DemoKernel();
        $kernel->boot();

        try {
            $router = $kernel->getContainer()->get('router');
            self::assertInstanceOf(RouterInterface::class, $router);
            $routes = $router->getRouteCollection();
            $console = new Application($kernel);

            foreach (new DemoTasks()->tasks() as $task) {
                self::assertNotSame([], $task->triggers, $task->title().' dit ce qui la lance');

                foreach ($task->triggers as $trigger) {
                    if ($trigger->isClock()) {
                        self::assertTrue($console->has((string) $trigger->command), \sprintf('« %s » est une commande', $trigger->command));

                        continue;
                    }

                    self::assertNotNull($routes->get((string) $trigger->event), \sprintf('« %s » est une page : un nom inventé ne se retrouve pas au journal', $trigger->event));
                    self::assertLessThanOrEqual(40, mb_strlen(self::title($trigger)), \sprintf('« %s » se lit en entier sur la carte', self::title($trigger)));
                }
            }
        } finally {
            $kernel->shutdown();
        }
    }

    /**
     * Le début de la phrase, dont la carte fait le titre du déclencheur.
     */
    private static function title(Trigger $trigger): string
    {
        return (string) preg_replace('/\s*[,(:;].*$/u', '', (string) $trigger->sentence);
    }
}
