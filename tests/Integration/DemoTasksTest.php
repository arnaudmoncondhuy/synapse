<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Integration;

use ArnaudMoncondhuy\Synapse\Brief;
use ArnaudMoncondhuy\Synapse\Conversation;
use ArnaudMoncondhuy\Synapse\Demo\DemoKernel;
use ArnaudMoncondhuy\Synapse\Demo\DemoSetup;
use ArnaudMoncondhuy\Synapse\Demo\DemoTasks;
use ArnaudMoncondhuy\Synapse\Demo\DemoWake;
use ArnaudMoncondhuy\Synapse\Prompts;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryPromptStore;
use ArnaudMoncondhuy\Synapse\ToolPlaces;
use ArnaudMoncondhuy\Synapse\Trigger;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Routing\RouterInterface;

/**
 * Les tâches de la démonstration, qui servent d'exemple aux applications : leurs déclencheurs, et ce
 * qu'elles donnent à lire.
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

    public function testTheDemoNamesEverythingItGivesToRead(): void
    {
        $brief = new Brief();
        $setup = new DemoSetup(new ToolPlaces(), new Prompts([new DemoTasks()], new InMemoryPromptStore(), $brief));
        $wake = new DemoWake($brief);
        $now = new \DateTimeImmutable('2026-12-26 07:00');
        $about = static fn (?string $subject): Conversation => new Conversation('fil', 'demo', $subject, 'assistant.chat', 'Un fil', $now, $now);

        foreach ([
            'la discussion' => $setup->instructions($about(null)),
            'la discussion sur une réparation' => $setup->instructions($about('dossier:R-2026-033')),
            'la consigne du réveil' => $wake->instructions(),
            'ce que voit le réveil' => $wake->brief('demo', $now),
        ] as $what => $text) {
            self::assertSame(0, $brief->readIn([$text])->undescribed, $what.' : la carte montrerait un écart');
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
