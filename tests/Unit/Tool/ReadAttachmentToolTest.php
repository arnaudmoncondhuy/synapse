<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit\Tool;

use ArnaudMoncondhuy\Synapse\Agent\RunScope;
use ArnaudMoncondhuy\Synapse\Agent\ToolFiles;
use ArnaudMoncondhuy\Synapse\CallContext;
use ArnaudMoncondhuy\Synapse\Conversation;
use ArnaudMoncondhuy\Synapse\Conversation\MessageCodec;
use ArnaudMoncondhuy\Synapse\ConversationMessage;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryConversations;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\TestPurpose;
use ArnaudMoncondhuy\Synapse\Tool\ReadAttachmentTool;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Message\Content\Document;
use Symfony\AI\Platform\Message\Message;

final class ReadAttachmentToolTest extends TestCase
{
    public function testAnAttachmentIsReadOnlyFromTheConversationTheAnswerBelongsTo(): void
    {
        $kept = new InMemoryConversations();
        $now = new \DateTimeImmutable('2026-12-17 10:00:00');

        foreach (['fil-1' => 'devis.pdf', 'fil-2' => 'secret.pdf'] as $thread => $name) {
            $kept->add(new Conversation($thread, 'compte-1', null, 'chat', 'Pièces', $now, $now));
            $encoded = MessageCodec::encode(Message::ofUser('Voici', new Document('%PDF-1.4 '.$name, 'application/pdf', $name)));
            \assert(null !== $encoded);
            $kept->replaceFrom($thread, 0, [new ConversationMessage('m-'.$thread, $thread, 0, $encoded[0], $encoded[1], $now)]);
        }

        $scope = new RunScope();
        $tool = new ReadAttachmentTool($kept, $scope);
        $read = static fn (string $name): ToolFiles|string => $scope->during(TestPurpose::Chat, new CallContext('compte-1', null, 'r', 'fil-1'), static fn (): ToolFiles|string => $tool($name));

        $found = $read('devis.pdf');
        self::assertInstanceOf(ToolFiles::class, $found);
        self::assertInstanceOf(Document::class, $found->files[0]);
        self::assertSame('%PDF-1.4 devis.pdf', $found->files[0]->asBinary());

        self::assertSame('Aucune pièce jointe de cette conversation ne s\'appelle « secret.pdf ». Celles qu\'elle contient : « devis.pdf ».', $read('secret.pdf'), 'celle d\'un autre fil ne se trouve pas');
        self::assertSame(ReadAttachmentTool::NO_CONVERSATION, $tool('devis.pdf'), 'hors d\'une conversation, rien ne se relit');
    }
}
