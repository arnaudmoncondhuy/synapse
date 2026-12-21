<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit\Testing;

use ArnaudMoncondhuy\Synapse\Conversation;
use ArnaudMoncondhuy\Synapse\Conversation\MessageCodec;
use ArnaudMoncondhuy\Synapse\ConversationMessage;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryConversations;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\MessageSearchScenario;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Message\Content\Document;
use Symfony\AI\Platform\Message\Message;

final class InMemoryConversationsTest extends TestCase
{
    public function testAnAttachmentComesBackWholeForTheModelAndOnlyByNameForTheThread(): void
    {
        $kept = new InMemoryConversations();
        $message = $this->stored($kept);

        self::assertArrayNotHasKey('data', $kept->messages('fil-1', 0, false)[0]->files()[1]);
        self::assertSame('%PDF-1.4 devis', $kept->attachment('fil-1', $message, 1)?->bytes);
        self::assertNull($kept->attachment('fil-2', $message, 1), 'une pièce jointe ne se trouve que dans son fil');

        $kept->replaceFrom('fil-1', 0, $kept->messages('fil-1', 0, false));
        self::assertSame('%PDF-1.4 devis', $kept->attachment('fil-1', $message, 1)?->bytes, 'un message relu sans ses fichiers les garde quand il se réécrit');

        $kept->replaceFrom('fil-1', 0, []);
        self::assertNull($kept->attachment('fil-1', $message, 1), 'un message remplacé emporte ses fichiers');
    }

    public function testMessagesAreFoundAcrossTheThreadsOfAnAccountByEveryCriterionAsInTheDatabase(): void
    {
        $kept = new InMemoryConversations();
        MessageSearchScenario::fill($kept);

        MessageSearchScenario::search($kept);
    }

    public function testTheDataOfAMessageChangeAloneAndTheSearchFollowsThemAsInTheDatabase(): void
    {
        $kept = new InMemoryConversations();
        MessageSearchScenario::fill($kept);

        MessageSearchScenario::change($kept);
    }

    private function stored(InMemoryConversations $kept): string
    {
        $now = new \DateTimeImmutable('2026-12-17 10:00:00');
        $kept->add(new Conversation('fil-1', 'compte-1', null, 'chat', 'Pièces', $now, $now));
        $encoded = MessageCodec::encode(Message::ofUser('Voici', new Document('%PDF-1.4 devis', 'application/pdf', 'devis.pdf')));
        \assert(null !== $encoded);
        $kept->replaceFrom('fil-1', 0, [new ConversationMessage('message-1', 'fil-1', 0, $encoded[0], $encoded[1], $now)]);

        return 'message-1';
    }
}
