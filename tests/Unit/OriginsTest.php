<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit;

use ArnaudMoncondhuy\Synapse\Bridge\Console\OriginOfCommands;
use ArnaudMoncondhuy\Synapse\Bridge\Messenger\OriginMiddleware;
use ArnaudMoncondhuy\Synapse\Bridge\Messenger\OriginStamp;
use ArnaudMoncondhuy\Synapse\Bridge\Web\OriginOfRequests;
use ArnaudMoncondhuy\Synapse\Origin;
use ArnaudMoncondhuy\Synapse\Origins;
use ArnaudMoncondhuy\Synapse\Task;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\TestPurpose;
use ArnaudMoncondhuy\Synapse\Trigger;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Symfony\Component\Messenger\Middleware\StackMiddleware;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;

/**
 * Ce qui a lancé chaque appel : la commande, le message, la page, ou un nom que l'application pose,
 * et ce que la carte en tire pour retrouver le déclencheur d'une tâche.
 */
final class OriginsTest extends TestCase
{
    public function testAWorkNamedInsideAnotherHasItAsParentAndGivesItBackEvenWhenItFails(): void
    {
        $origins = new Origins();
        $seen = [];

        $origins->during('app:jarvis:reveiller', static function () use ($origins, &$seen): void {
            $origins->during('App\\Message\\WakeUp', static function () use ($origins, &$seen): void {
                $origins->mark('place_change');
                $seen[] = $origins->current();
            });

            try {
                $origins->during('recherche', static fn () => throw new \RuntimeException('panne'));
            } catch (\RuntimeException) {
            }

            $seen[] = $origins->current();
        });

        self::assertEquals([new Origin('App\\Message\\WakeUp', 'place_change', 'app:jarvis:reveiller'), new Origin('app:jarvis:reveiller')], $seen);
        self::assertNull($origins->current(), 'tout se referme');
    }

    public function testAnEmptyNameOpensNothingAndANameIsCutToWhatTheLogKeeps(): void
    {
        $origins = new Origins();

        self::assertFalse($origins->enter('  '));
        self::assertNull($origins->current());
        self::assertTrue($origins->enter(str_repeat('a', 300), str_repeat('b', 100)));
        self::assertSame(Origin::NAME_LENGTH, mb_strlen((string) $origins->current()?->name));
        self::assertSame(Origin::CASE_LENGTH, mb_strlen((string) $origins->current()?->case));

        $origins->reset();
        self::assertNull($origins->current(), 'entre deux requêtes, rien ne reste ouvert');
    }

    public function testAMessageSentDuringAWorkCarriesItsNameToTheWorkerThatReceivesIt(): void
    {
        $sender = new Origins();
        $middleware = new OriginMiddleware($sender);
        $sent = null;

        $sender->during('app_note_new', static function () use ($middleware, &$sent): void {
            $sent = $middleware->handle(new Envelope(new \stdClass()), self::stack(static fn (): null => null));
        });

        self::assertInstanceOf(Envelope::class, $sent);
        self::assertSame('app_note_new', $sent->last(OriginStamp::class)?->parent);

        $worker = new Origins();
        $worker->enter('messenger:consume');
        $inside = null;
        (new OriginMiddleware($worker))->handle($sent->with(new ReceivedStamp('async')), self::stack(static function () use ($worker, &$inside): void {
            $inside = $worker->current();
        }));

        self::assertEquals(new Origin(\stdClass::class, null, 'app_note_new'), $inside, 'le message reçu a pour parent ce qui l\'a envoyé, pas le worker');
        self::assertSame('messenger:consume', $worker->current()?->name, 'le message refermé, le worker reprend');
    }

    public function testAMessageHandledAtOnceHasTheWorkAroundItAsParent(): void
    {
        $origins = new Origins();
        $inside = null;

        $origins->during('app:notes:lire', static function () use ($origins, &$inside): void {
            (new OriginMiddleware($origins))->handle(new Envelope(new \stdClass()), self::stack(static function () use ($origins, &$inside): void {
                $inside = $origins->current();
            }));
        });

        self::assertEquals(new Origin(\stdClass::class, null, 'app:notes:lire'), $inside);
    }

    public function testACommandAndAPageNameTheirWorkUntilTheyEnd(): void
    {
        $origins = new Origins();
        $commands = new OriginOfCommands($origins);
        $command = new Command('app:notes:lire');
        $commands->onCommand(new ConsoleCommandEvent($command, new ArrayInput([]), new NullOutput()));
        self::assertSame('app:notes:lire', $origins->current()?->name);
        $commands->onTerminate(new ConsoleTerminateEvent($command, new ArrayInput([]), new NullOutput(), 0));
        self::assertNull($origins->current());

        $pages = new OriginOfRequests($origins);
        $kernel = $this->createStub(HttpKernelInterface::class);
        $request = new Request(attributes: ['_route' => 'app_note_new']);
        $pages->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::SUB_REQUEST));
        self::assertNull($origins->current(), 'une sous-requête ne nomme rien');
        $pages->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        self::assertSame('app_note_new', $origins->current()?->name);
        $pages->onTerminate(new TerminateEvent($kernel, $request, new Response()));
        self::assertNull($origins->current(), 'la page envoyée, son travail se referme');
    }

    public function testTheTriggerOfACallIsTheOneThatFitsItsOriginBest(): void
    {
        $clock = Trigger::cron('*/5 * * * *', 'app:jarvis:reveiller');
        $place = Trigger::event('App\\Message\\WakeUp', 'quand tu changes de lieu', 'place_change');
        $any = Trigger::event('App\\Message\\WakeUp', 'à un réveil');
        $task = new Task(TestPurpose::Sorting, [$clock, $place, $any]);

        self::assertSame($place, $task->triggerOf('App\\Message\\WakeUp', 'place_change', 'app_place'), 'le même cas d\'abord');
        self::assertSame($any, $task->triggerOf('App\\Message\\WakeUp', 'mails', 'app:jarvis:reveiller'), 'puis le même événement sans cas, avant la commande qui l\'a envoyé');
        self::assertSame($clock, $task->triggerOf('app:jarvis:reveiller'), 'la commande elle-même');
        self::assertSame($clock, new Task(TestPurpose::Sorting, [$clock, $place])->triggerOf('App\\Message\\WakeUp', 'morning', 'app:jarvis:reveiller'), 'puis la commande qui a envoyé le message');
        self::assertNull($task->triggerOf('app_note_new'));
        self::assertNull($task->triggerOf(null));
    }

    /**
     * La suite d'un bus : ce que fait le gestionnaire, puis la fin.
     *
     * @param \Closure(): void|\Closure(): null $handler
     */
    private static function stack(\Closure $handler): StackInterface
    {
        return new StackMiddleware(new class($handler) implements MiddlewareInterface {
            public function __construct(private readonly \Closure $handler)
            {
            }

            public function handle(Envelope $envelope, StackInterface $stack): Envelope
            {
                ($this->handler)();

                return $envelope;
            }
        });
    }
}
