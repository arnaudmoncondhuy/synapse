<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit\Bridge;

use ArnaudMoncondhuy\Synapse\Bridge\Testing\ScriptedPlatform;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Result\Stream\Delta\TextDelta;
use Symfony\AI\Platform\Result\StreamResult;

final class ScriptedPlatformTest extends TestCase
{
    public function testItAnswersInOrderRepeatsTheLastReplyAndKeepsEachCall(): void
    {
        $platform = new ScriptedPlatform(['un', 'deux']);
        $ask = static fn (array $options = []): mixed => $platform->invoke('modele', new MessageBag(Message::ofUser('?')), $options)->getResult();

        self::assertSame('un', $ask()->getContent());
        self::assertSame('deux', $ask(['tools' => [['type' => 'function', 'function' => ['name' => 'enregistrer']]]])->getContent());

        $stream = $ask(['stream' => true]);
        self::assertInstanceOf(StreamResult::class, $stream);
        self::assertSame(['deux'], array_values(array_map(static fn (TextDelta $delta): string => $delta->getText(), array_filter(iterator_to_array($stream->getContent(), false), static fn (mixed $part): bool => $part instanceof TextDelta))));

        self::assertSame([
            ['model' => 'modele', 'tools' => []],
            ['model' => 'modele', 'tools' => ['enregistrer']],
            ['model' => 'modele', 'tools' => []],
        ], $platform->calls());
    }
}
