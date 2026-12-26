<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit\Conversation;

use ArnaudMoncondhuy\Synapse\Conversation\LiveDraft;
use ArnaudMoncondhuy\Synapse\ConversationMessage;
use ArnaudMoncondhuy\Synapse\Conversations;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class LiveDraftTest extends TestCase
{
    public function testTheTextBeingWrittenGoesToTheDatabaseAFewTimesASecondNotAtEachPiece(): void
    {
        $written = [];
        $clock = new MockClock('2026-12-26 10:00:00');
        $draft = new LiveDraft($this->store($written), $clock, 'fil', 'message');

        for ($piece = 0; $piece < 200; ++$piece) {
            $draft->add('mot ');
            $clock->sleep(0.02);
        }

        self::assertSame('mot ', $written[0], 'le premier morceau se montre aussitôt');
        self::assertGreaterThan(6, \count($written));
        self::assertLessThanOrEqual(12, \count($written), 'quatre secondes de texte, trois écritures par seconde au plus');

        $draft->keep();
        self::assertSame(str_repeat('mot ', 200), end($written));
        $count = \count($written);
        $draft->keep();
        self::assertCount($count, $written, 'rien de neuf ne s\'écrit pas');

        $draft->erase();
        self::assertNull(end($written));
    }

    public function testWithoutAMessageToKeepItOnNothingIsWritten(): void
    {
        $written = [];
        $draft = new LiveDraft($this->store($written), new MockClock(), 'fil', null);

        $draft->add('mot');
        $draft->keep();
        $draft->erase();

        self::assertSame([], $written);
    }

    /**
     * @param list<string|null> $written
     */
    private function store(array &$written): Conversations
    {
        $store = $this->createStub(Conversations::class);
        $store->method('locked')->willReturnCallback(static fn (string $conversation, \Closure $change): mixed => $change());
        $store->method('annotate')->willReturnCallback(static function (string $message, array $marks) use (&$written): bool {
            $text = $marks[ConversationMessage::WRITING];
            \assert(null === $text || \is_string($text));
            $written[] = $text;

            return true;
        });

        return $store;
    }
}
