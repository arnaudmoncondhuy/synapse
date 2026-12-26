<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit\Tool;

use ArnaudMoncondhuy\Synapse\Agent\OutsideText;
use ArnaudMoncondhuy\Synapse\Agent\RunScope;
use ArnaudMoncondhuy\Synapse\Agent\ToolFiles;
use ArnaudMoncondhuy\Synapse\CallContext;
use ArnaudMoncondhuy\Synapse\Conversation;
use ArnaudMoncondhuy\Synapse\Conversation\CitedFile;
use ArnaudMoncondhuy\Synapse\Conversation\MessageCodec;
use ArnaudMoncondhuy\Synapse\ConversationMessage;
use ArnaudMoncondhuy\Synapse\FileReference;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryConversations;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\TestFiles;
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
        $read = static fn (string $name): ToolFiles|OutsideText|string => $scope->during(TestPurpose::Chat, new CallContext('compte-1', null, 'r', 'fil-1'), static fn (): ToolFiles|OutsideText|string => $tool($name));

        $found = $read('devis.pdf');
        self::assertInstanceOf(ToolFiles::class, $found);
        self::assertInstanceOf(Document::class, $found->files[0]);
        self::assertSame('%PDF-1.4 devis.pdf', $found->files[0]->asBinary());

        self::assertSame('Aucune pièce jointe de cette conversation ne s\'appelle « secret.pdf ». Celles qu\'elle contient : « devis.pdf ».', $read('secret.pdf'), 'celle d\'un autre fil ne se trouve pas');
        self::assertSame(ReadAttachmentTool::NO_CONVERSATION, $tool('devis.pdf'), 'hors d\'une conversation, rien ne se relit');
    }

    public function testAFileWhoseNameWasCleanedIsStillFoundByTheNameTheModelRead(): void
    {
        $kept = new InMemoryConversations();
        $now = new \DateTimeImmutable('2026-12-17 10:00:00');
        $kept->add(new Conversation('fil-1', 'anne', null, 'chat', 'Pièces', $now, $now));
        $encoded = MessageCodec::encode(Message::ofUser('Voici', new Document('%PDF-1.4 x', 'application/pdf', "devis «\u{200B}cuisine»\n.pdf")));
        \assert(null !== $encoded);
        $kept->replaceFrom('fil-1', 0, [new ConversationMessage('m-1', 'fil-1', 0, $encoded[0], $encoded[1], $now)]);
        $scope = new RunScope();
        $tool = new ReadAttachmentTool($kept, $scope);

        $found = $scope->during(TestPurpose::Chat, new CallContext('anne', null, 'r', 'fil-1'), static fn (): ToolFiles|OutsideText|string => $tool('devis "cuisine" .pdf'));

        self::assertInstanceOf(ToolFiles::class, $found);
        self::assertSame('Voici la pièce jointe « devis "cuisine" .pdf ».', $found->text);
    }

    public function testACitedFileIsReopenedByTheApplicationForThePersonOfTheThread(): void
    {
        $kept = new InMemoryConversations();
        $now = new \DateTimeImmutable('2026-12-17 10:00:00');
        $kept->add(new Conversation('fil-1', 'anne', null, 'chat', 'Fiche', $now, $now));
        $encoded = MessageCodec::encode(Message::ofUser('Voici', new CitedFile(new FileReference('fiche:1', 'Fiche 1.txt', 'text/plain'))));
        \assert(null !== $encoded);
        $kept->replaceFrom('fil-1', 0, [new ConversationMessage('m-1', 'fil-1', 0, $encoded[0], $encoded[1], $now)]);
        $files = new TestFiles();
        $scope = new RunScope();
        $tool = new ReadAttachmentTool($kept, $scope, $files);
        $read = static fn (string $account): ToolFiles|OutsideText|string => $scope->during(TestPurpose::Chat, new CallContext($account, null, 'r', 'fil-1'), static fn (): ToolFiles|OutsideText|string => $tool('Fiche 1.txt'));

        $found = $read('anne');
        self::assertInstanceOf(OutsideText::class, $found, 'un texte venu de l\'application part dans son cadre');
        self::assertStringContainsString('appelé le matin', $found->text);
        self::assertIsString($read('paul'), 'sans le droit de la lire, rien ne revient');
    }
}
