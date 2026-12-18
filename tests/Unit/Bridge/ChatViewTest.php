<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit\Bridge;

use ArnaudMoncondhuy\Synapse\Bridge\Web\ChatView;
use ArnaudMoncondhuy\Synapse\Conversation;
use PHPUnit\Framework\TestCase;

final class ChatViewTest extends TestCase
{
    public function testTheThreadsAreGroupedByThePeriodOfTheirLastExchangeAndEmptyPeriodsAreLeftOut(): void
    {
        $thread = static fn (string $title, string $at): Conversation => new Conversation($title, 'anne', null, 'chat', $title, new \DateTimeImmutable($at), new \DateTimeImmutable($at));
        $view = new ChatView(null, null, [
            $thread('ce matin', '2026-12-18 08:00'),
            $thread('hier soir', '2026-12-17 23:30'),
            $thread('lundi', '2026-12-14 10:00'),
            $thread('l\'an dernier', '2025-11-02 10:00'),
        ], [], [], now: new \DateTimeImmutable('2026-12-18 11:00'));

        self::assertSame(
            ['Aujourd\'hui' => ['ce matin'], 'Hier' => ['hier soir'], 'Les sept derniers jours' => ['lundi'], 'Plus ancien' => ['l\'an dernier']],
            array_combine(array_column($view->periods(), 'label'), array_map(static fn (array $period): array => array_map(static fn (Conversation $conversation): string => $conversation->title, $period['conversations']), $view->periods())),
        );
    }
}
