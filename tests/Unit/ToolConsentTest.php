<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit;

use ArnaudMoncondhuy\Synapse\ToolConsent;
use PHPUnit\Framework\TestCase;

final class ToolConsentTest extends TestCase
{
    public function testTheChoicesSpeakTheWordsOfTheClaudeConnectorsScreen(): void
    {
        self::assertSame('Toujours autoriser', ToolConsent::Always->label());
        self::assertSame('Toujours demander', ToolConsent::Ask->label());
        self::assertSame('Bloqué', ToolConsent::Forbidden->label());
    }

    public function testEachChoiceExplainsItselfToThePersonWithTheNameTheApplicationGivesTheAssistant(): void
    {
        self::assertSame('Jarvis s\'en sert sans demander à chaque fois.', ToolConsent::Always->explain('Jarvis'));
        self::assertSame('Jarvis demande ton accord avant chaque utilisation.', ToolConsent::Ask->explain('Jarvis'));
        self::assertSame('Jarvis ne peut pas utiliser cet outil.', ToolConsent::Forbidden->explain(' Jarvis '));
        self::assertSame('L\'assistant ne peut pas utiliser cet outil.', ToolConsent::Forbidden->explain(''));
    }

    public function testTheStoredValuesDoNotChangeWithTheWords(): void
    {
        self::assertSame(['forbidden', 'ask', 'always'], json_decode(json_encode(ToolConsent::cases(), \JSON_THROW_ON_ERROR), true, 512, \JSON_THROW_ON_ERROR));
    }
}
