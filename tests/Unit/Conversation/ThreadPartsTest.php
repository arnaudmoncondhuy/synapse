<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit\Conversation;

use ArnaudMoncondhuy\Synapse\Conversation\MessageCodec;
use ArnaudMoncondhuy\Synapse\Conversation\Title;
use ArnaudMoncondhuy\Synapse\MessageRole;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\Content\Document;
use Symfony\AI\Platform\Message\Content\Text;
use Symfony\AI\Platform\Message\Content\Thinking;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\ToolCallMessage;
use Symfony\AI\Platform\Message\UserMessage;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallResult;

final class ThreadPartsTest extends TestCase
{
    public function testATitleIsTheFirstLineCutBetweenTwoWordsWithoutSecrets(): void
    {
        $title = Title::from("Le code wifi est mdp : Tr0ub4dor!42\nmerci");
        self::assertStringStartsWith('Le code wifi est', $title);
        self::assertStringNotContainsString('Tr0ub4dor', $title);
        self::assertStringNotContainsString('merci', $title);
        self::assertSame('Prépare le devis de la cuisine de madame Martin avec les…', Title::from('Prépare le devis de la cuisine de madame Martin avec les meubles du catalogue'));
        self::assertSame('Panne du four', Title::from("Panne\u{202E} du\u{200B} four"), 'ni signe invisible, qui retournerait la ligne');
    }

    public function testAMessageComesBackAsItWasWrittenWithItsAttachmentsAndToolCalls(): void
    {
        $call = new ToolCall('c1', 'look_up', ['name' => 'Paul'], 'signature-gemini');
        $messages = [
            Message::ofUser('Lis ceci', new Document('%PDF-1.4 contenu', 'application/pdf')),
            Message::ofAssistant('Je regarde.', new ToolCallResult([$call])),
            Message::ofToolCall($call, 'Fiche de Paul'),
        ];

        $back = array_map(static function ($message) {
            $encoded = MessageCodec::encode($message);
            self::assertNotNull($encoded);

            return MessageCodec::decode($encoded[0], json_decode((string) json_encode($encoded[1]), true));
        }, $messages);

        self::assertInstanceOf(UserMessage::class, $back[0]);
        self::assertInstanceOf(Text::class, $back[0]->getContent()[0]);
        $document = $back[0]->getContent()[1];
        self::assertInstanceOf(Document::class, $document);
        self::assertSame('%PDF-1.4 contenu', $document->asBinary());
        self::assertInstanceOf(AssistantMessage::class, $back[1]);
        self::assertSame('Je regarde.', $back[1]->asText());
        self::assertSame('signature-gemini', $back[1]->getToolCalls()[0]->getSignature());
        self::assertInstanceOf(ToolCallMessage::class, $back[2]);
        self::assertSame(['name' => 'Paul'], $back[2]->getToolCall()->getArguments());
        self::assertSame('Fiche de Paul', $back[2]->asText());
    }

    public function testWhatTheModelThoughtIsKeptOnlyBeforeToolCalls(): void
    {
        $call = new ToolCall('c1', 'look_up', ['name' => 'Paul']);
        $calling = MessageCodec::encode(new AssistantMessage(new Thinking('Il faut la fiche.', 'sig-claude'), $call));
        $answering = MessageCodec::encode(new AssistantMessage(new Thinking('Je conclus.', 'sig'), new Text('Voici Paul.')));
        self::assertNotNull($calling);
        self::assertNotNull($answering);

        $back = MessageCodec::decode($calling[0], $calling[1]);
        self::assertInstanceOf(AssistantMessage::class, $back);
        self::assertSame('sig-claude', $back->getThinking()[0]->getSignature());
        self::assertArrayNotHasKey('thinking', $answering[1]);
    }

    public function testAnAnswerWithoutTextOrToolCallIsNotKept(): void
    {
        self::assertNull(MessageCodec::encode(new AssistantMessage(new Text(''))));
    }

    public function testTheInstructionIsNotKeptInTheThread(): void
    {
        self::assertNull(MessageCodec::encode(Message::forSystem('Tu aides la personne.')));
        self::assertSame('Bonjour', MessageCodec::readable(MessageRole::User, ['parts' => [['type' => 'text', 'text' => 'Bonjour'], ['type' => 'image', 'data' => '']]]));
    }
}
