<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit\Bridge;

use ArnaudMoncondhuy\Synapse\Bridge\Anthropic\ClaudeCatalog;
use ArnaudMoncondhuy\Synapse\Bridge\Anthropic\KeepInstructions;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Bridge\Anthropic\Claude;
use Symfony\AI\Platform\Bridge\Anthropic\Factory;
use Symfony\AI\Platform\Event\InvocationEvent;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\Tool\ExecutionReference;
use Symfony\AI\Platform\Tool\Tool;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;

final class KeepInstructionsTest extends TestCase
{
    private const array MARK = ['type' => 'ephemeral'];

    public function testTheInstructionsOfClaudeAreKeptApartSoThatTheNextMessageReadsThemAgain(): void
    {
        $first = $this->sent(new MessageBag(Message::forSystem('Tu es un assistant.'), Message::ofUser('Bonjour')), ['cache_control' => self::MARK]);
        $next = $this->sent(new MessageBag(Message::forSystem('Tu es un assistant.'), Message::ofUser('Et demain ?')), ['cache_control' => self::MARK]);

        self::assertSame([['type' => 'text', 'text' => 'Tu es un assistant.', 'cache_control' => self::MARK]], $first['system']);
        self::assertSame($first['system'], $next['system'], 'un autre message laisse la même consigne, gardée au même endroit');
        self::assertSame(self::MARK, $first['cache_control'], 'la marque de l\'appel reste : elle sert d\'une étape à l\'autre de la réponse');
        self::assertSame(['user'], array_column($first['messages'], 'role'));
    }

    public function testACallThatKeepsNothingSendsItsInstructionsWithoutAnyMark(): void
    {
        $body = $this->sent(new MessageBag(Message::forSystem('Tu es un assistant.'), Message::ofUser('Bonjour')), []);

        self::assertSame([['type' => 'text', 'text' => 'Tu es un assistant.']], $body['system']);
        self::assertStringNotContainsString('cache_control', json_encode($body, \JSON_THROW_ON_ERROR));
    }

    public function testACallWithoutInstructionsIsLeftAsItIs(): void
    {
        foreach ([new MessageBag(Message::ofUser('Bonjour')), new MessageBag(Message::forSystem(' '), Message::ofUser('Bonjour'))] as $messages) {
            $event = new InvocationEvent(new Claude('claude-test'), $messages, ['cache_control' => self::MARK]);
            new KeepInstructions()($event);

            self::assertSame($messages, $event->getInput());
            self::assertSame(['cache_control' => self::MARK], $event->getOptions());
        }
    }

    public function testAnotherModelThanClaudeKeepsItsInstructionsInTheMessages(): void
    {
        $messages = new MessageBag(Message::forSystem('Tu es un assistant.'), Message::ofUser('Bonjour'));
        $event = new InvocationEvent(new Model('gemini-test'), $messages, ['cache_control' => self::MARK]);
        new KeepInstructions()($event);

        self::assertSame($messages, $event->getInput());
        self::assertArrayNotHasKey('system', $event->getOptions());
    }

    public function testAListenerOfTheApplicationStillReadsTheInstructionsInTheMessages(): void
    {
        $read = null;
        $this->sent(new MessageBag(Message::forSystem('Tu es un assistant.'), Message::ofUser('Bonjour')), ['cache_control' => self::MARK], static function (InvocationEvent $event) use (&$read): void {
            $input = $event->getInput();
            $read = $input instanceof MessageBag ? $input->getSystemMessage()?->getContent() : null;
        });

        self::assertSame('Tu es un assistant.', $read);
    }

    /** L'API n'accepte que quatre marques par appel, celle de la racine comprise. */
    public function testTheMarksNeverPassTheFourThatTheApiAcceptsEvenWhenTheBridgePlacesItsOwn(): void
    {
        $tool = new Tool(new ExecutionReference(self::class), 'lire_la_note', 'Lit une note.', ['type' => 'object', 'properties' => ['id' => ['type' => 'string', 'description' => 'La note.']], 'required' => ['id'], 'additionalProperties' => false]);

        foreach (['none' => 2, 'short' => 4] as $retention => $marks) {
            $body = $this->sent(new MessageBag(Message::forSystem('Tu es un assistant.'), Message::ofUser('Bonjour')), ['cache_control' => self::MARK, 'tools' => [$tool]], null, $retention);

            self::assertSame($marks, substr_count(json_encode($body, \JSON_THROW_ON_ERROR), '"cache_control"'), $retention);
        }
    }

    /**
     * Ce qui part chez Anthropic, par le vrai pont.
     *
     * @param array<string, mixed>  $options
     * @param 'none'|'short'|'long' $retention
     *
     * @return array<string, mixed>
     */
    private function sent(MessageBag $messages, array $options, ?\Closure $listener = null, string $retention = 'none'): array
    {
        $body = [];
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$body): JsonMockResponse {
            $body = json_decode((string) ($options['body'] ?? '{}'), true);

            return new JsonMockResponse(['id' => 'm', 'type' => 'message', 'role' => 'assistant', 'content' => [['type' => 'text', 'text' => 'ok']], 'stop_reason' => 'end_turn', 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]);
        });
        $events = new EventDispatcher();
        $events->addListener(InvocationEvent::class, new KeepInstructions(), KeepInstructions::PRIORITY);

        if (null !== $listener) {
            $events->addListener(InvocationEvent::class, $listener);
        }

        Factory::createPlatform('clé-test', $http, new ClaudeCatalog(), eventDispatcher: $events, cacheRetention: $retention)->invoke('claude-haiku-4-5', $messages, $options)->getResult();

        return $body;
    }
}
