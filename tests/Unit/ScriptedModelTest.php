<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallResult;
use Symfony\AI\Platform\Test\MockPlatformFactory;

/**
 * Le faux modèle sur lequel s'éprouve la boucle : celui de Symfony AI, scénarisé pas à pas.
 *
 * Il rejoue un échange écrit d'avance, sans réseau et sans coût. Ce test fixe ce dont la
 * boucle dépendra : un premier pas qui demande un outil, un second qui répond.
 */
final class ScriptedModelTest extends TestCase
{
    public function testAScriptedModelAsksForAToolThenAnswers(): void
    {
        $step = 0;
        $platform = MockPlatformFactory::createPlatform(static function () use (&$step): ToolCallResult|string {
            return 0 === $step++
                ? new ToolCallResult([new ToolCall('call-1', 'search_catalog', ['title' => 'Germinal'])])
                : 'Germinal est disponible.';
        });

        $messages = new MessageBag(Message::ofUser('Germinal est-il disponible ?'));

        $first = $platform->invoke('scripted', $messages)->getResult();
        self::assertInstanceOf(ToolCallResult::class, $first);
        self::assertSame('search_catalog', $first->getContent()[0]->getName());

        $second = $platform->invoke('scripted', $messages)->getResult();
        self::assertSame('Germinal est disponible.', $second->getContent());
    }
}
