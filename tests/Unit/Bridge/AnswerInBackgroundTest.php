<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit\Bridge;

use ArnaudMoncondhuy\Synapse\Agent\Assistant;
use ArnaudMoncondhuy\Synapse\Agent\RunScope;
use ArnaudMoncondhuy\Synapse\AnswerRequest;
use ArnaudMoncondhuy\Synapse\Bridge\Http\LiveAnswer;
use ArnaudMoncondhuy\Synapse\Bridge\Messenger\AnswerInBackground;
use ArnaudMoncondhuy\Synapse\Bridge\Messenger\AnswerInBackgroundHandler;
use ArnaudMoncondhuy\Synapse\Bridge\Messenger\MessengerAnswerQueue;
use ArnaudMoncondhuy\Synapse\Bridge\Security\PermissionToolAccess;
use ArnaudMoncondhuy\Synapse\Conversation\Chat;
use ArnaudMoncondhuy\Synapse\Gateway\Ceilings;
use ArnaudMoncondhuy\Synapse\Gateway\Gateway;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryCallLog;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryConversations;
use ArnaudMoncondhuy\Synapse\Testing\InMemorySettingsStore;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\TestPurpose;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Toolbox\Toolbox;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

final class AnswerInBackgroundTest extends TestCase
{
    public function testTheQueueSendsTheRequestOnTheBusAsAMessageThatCarriesNoContent(): void
    {
        $bus = new class implements MessageBusInterface {
            /** @var list<object> */
            public array $sent = [];

            public function dispatch(object $message, array $stamps = []): Envelope
            {
                $this->sent[] = $message;

                return new Envelope($message);
            }
        };
        $request = new AnswerRequest('fil-1', AnswerRequest::SAY, 3, 'Tu aides.');

        new MessengerAnswerQueue($bus)->queue($request);

        self::assertEquals([new AnswerInBackground($request)], $bus->sent);
        self::assertEquals($request, unserialize(serialize($request)), 'le message passe par un transport');
    }

    public function testAnAnswerThatFailsInTheWorkerIsToldInTheThreadAndNeverThrownBackToTheTransport(): void
    {
        $conversations = new InMemoryConversations();
        $clock = new MockClock('2026-12-21 10:00:00');
        $log = new InMemoryCallLog();
        $store = new InMemorySettingsStore();
        $gateway = new Gateway($store, new ServiceLocator([]), new Ceilings($log, $clock), $log, $clock);
        $chat = new Chat(new Assistant($gateway, new Toolbox([]), new PermissionToolAccess(), $store, $log, new RunScope()), $conversations, $clock, TestPurpose::class);
        $thread = $chat->open(TestPurpose::Chat, 'compte-1');
        $request = new AnswerRequest($thread->id, AnswerRequest::SAY, 0);

        new AnswerInBackgroundHandler($chat)(new AnswerInBackground($request));

        $kept = $conversations->find($thread->id);
        self::assertSame(LiveAnswer::NOT_READY, $kept?->failure, 'sans réglages, la phrase qui le dit');
        self::assertNull($kept->doing);
    }
}
