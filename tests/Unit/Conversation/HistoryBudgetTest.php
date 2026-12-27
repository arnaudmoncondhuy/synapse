<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit\Conversation;

use ArnaudMoncondhuy\Synapse\Conversation;
use ArnaudMoncondhuy\Synapse\Conversation\HistoryBudget;
use ArnaudMoncondhuy\Synapse\ConversationMessage;
use ArnaudMoncondhuy\Synapse\MessageRole;
use PHPUnit\Framework\TestCase;

final class HistoryBudgetTest extends TestCase
{
    public function testWhatThePersonJustSaidIsKeptHoweverLong(): void
    {
        $messages = [self::said(0, MessageRole::User, 'court'), self::said(1, MessageRole::Assistant, 'court'), self::said(2, MessageRole::User, str_repeat('long ', 40_000))];

        [$kept, $dropped] = HistoryBudget::within($messages);

        self::assertTrue($dropped);
        self::assertSame([2], array_map(static fn (ConversationMessage $message): int => $message->position, $kept));
        self::assertSame(2, HistoryBudget::toSummarize($messages), 'le dernier message de la personne ne se résume pas');
    }

    public function testAThreadAlwaysStartsWithWhatThePersonSaidEvenWhenToolResultsWeighMost(): void
    {
        $messages = [
            self::said(0, MessageRole::User, 'Cherche'),
            self::said(1, MessageRole::Assistant, 'Je cherche'),
            self::said(2, MessageRole::Tool, str_repeat('résultat ', 20_000)),
            self::said(3, MessageRole::Tool, str_repeat('résultat ', 20_000)),
        ];

        [$kept] = HistoryBudget::within($messages);

        self::assertSame(MessageRole::User, $kept[0]->role);
    }

    public function testAFileAProgramMadeWeighsNothingSinceTheModelReadsOnlyItsName(): void
    {
        $said = self::said(1, MessageRole::Tool, 'Fait.');
        $with = $said->withContent($said->content + ['parts' => [['type' => 'image', 'name' => 'graphique.png']]]);

        self::assertSame(HistoryBudget::weightOfMessage($said), HistoryBudget::weightOfMessage($with));
    }

    public function testAStepLongerThanItsColumnIsCut(): void
    {
        $now = new \DateTimeImmutable();
        $thread = new Conversation('id', null, null, 'chat', '', $now, $now);

        self::assertSame(Conversation::DOING_LENGTH, mb_strlen((string) $thread->doing(str_repeat('é', 200), $now)->doing));
    }

    private static function said(int $position, MessageRole $role, string $text): ConversationMessage
    {
        $content = match ($role) {
            MessageRole::User => ['parts' => [['type' => 'text', 'text' => $text]]],
            MessageRole::Assistant => ['text' => $text, 'calls' => []],
            MessageRole::Tool => ['call' => ['id' => 'c'.$position, 'name' => 'look_up', 'arguments' => []], 'result' => $text],
        };

        return new ConversationMessage('m'.$position, 'fil', $position, $role, $content, new \DateTimeImmutable());
    }
}
