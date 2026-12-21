<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit;

use ArnaudMoncondhuy\Synapse\Bridge\Messenger\BurstDispatcher;
use ArnaudMoncondhuy\Synapse\Bridge\Messenger\BurstMiddleware;
use ArnaudMoncondhuy\Synapse\Bridge\Messenger\BurstStamp;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryBursts;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;

/**
 * Le recalcul unique après une rafale.
 */
final class BurstsTest extends TestCase
{
    public function testABurstOfRequestsDoesTheWorkOnceByItsLastRequest(): void
    {
        $bursts = new InMemoryBursts();
        $clock = new MockClock('2026-12-21 10:00:00');
        $tickets = [];

        for ($change = 0; $change < 5; ++$change) {
            $tickets[] = $bursts->note('themes:anne', $clock->now());
            $clock->modify('+2 seconds');
        }

        $passed = array_map(static fn (string $ticket): bool => $bursts->pass('themes:anne', $ticket, $clock->now()), $tickets);

        self::assertSame([false, false, false, false, true], $passed, 'seule la dernière demande fait le travail');
        self::assertNull($bursts->get('themes:anne'), 'puis la rafale se ferme');
        self::assertFalse($bursts->pass('themes:anne', $tickets[4], $clock->now()), 'un même ticket ne passe qu\'une fois');
    }

    public function testABurstThatLastsTooLongLetsOneRequestThroughOnTheWay(): void
    {
        $bursts = new InMemoryBursts();
        $clock = new MockClock('2026-12-21 10:00:00');
        $first = $bursts->note('themes:anne', $clock->now());
        $clock->modify('+10 minutes');
        $last = $bursts->note('themes:anne', $clock->now());

        self::assertFalse($bursts->pass('themes:anne', $first, $clock->now(), longest: 900), 'la rafale ne dure pas encore assez');
        self::assertTrue($bursts->pass('themes:anne', $first, $clock->now()->modify('+6 minutes'), longest: 900), 'une rafale trop longue laisse passer une demande en route');
        self::assertFalse($bursts->pass('themes:anne', $first, $clock->now()->modify('+7 minutes'), longest: 900), 'et repart de zéro');
        self::assertTrue($bursts->pass('themes:anne', $last, $clock->now()->modify('+7 minutes'), longest: 900), 'la dernière fait encore le travail');
    }

    public function testOnlyTheLastMessageOfABurstIsHandledAndARetryAlwaysIs(): void
    {
        $bursts = new InMemoryBursts();
        $clock = new MockClock('2026-12-21 10:00:00');
        $handled = new Handled();
        $seen = static fn (): array => $handled->changes;
        $bus = new MessageBus([
            new BurstMiddleware($bursts, $clock),
            new HandleMessageMiddleware(new HandlersLocator([Rethink::class => [static function (Rethink $message) use ($handled): void {
                $handled->changes[] = $message->change;
            }]])),
        ]);
        $sent = [];
        $transport = new class($sent) implements MessageBusInterface {
            /** @param list<Envelope> $sent */
            public function __construct(public array &$sent)
            {
            }

            public function dispatch(object $message, array $stamps = []): Envelope
            {
                return $this->sent[] = Envelope::wrap($message, $stamps);
            }
        };
        $dispatcher = new BurstDispatcher($transport, $bursts, $clock);

        foreach ([1, 2, 3] as $change) {
            $dispatcher->dispatch(new Rethink($change), 'rethink:anne', 30);
        }

        self::assertSame(30_000, $sent[0]->last(DelayStamp::class)?->getDelay(), 'chaque envoi attend le calme');

        foreach ($sent as $envelope) {
            $bus->dispatch($envelope->with(new ReceivedStamp('async')));
        }

        self::assertSame([3], $seen(), 'le dernier message seul fait le travail, les autres s\'écartent sans erreur');

        $bus->dispatch($sent[2]->with(new ReceivedStamp('async'), new RedeliveryStamp(1)));
        self::assertSame([3, 3], $seen(), 'un message qui revient après un échec a déjà eu son tour : il passe');

        $bus->dispatch(new Rethink(4), [new BurstStamp('rethink:paul', $bursts->note('rethink:paul', $clock->now()))]);
        self::assertSame([3, 3, 4], $seen(), 'traité dès l\'envoi, sans transport, le message passe');
        self::assertNull($bursts->get('rethink:paul'), 'et ferme sa rafale');
    }
}

final class Handled
{
    /** @var list<int> */
    public array $changes = [];
}

final readonly class Rethink
{
    public function __construct(
        public int $change,
    ) {
    }
}
