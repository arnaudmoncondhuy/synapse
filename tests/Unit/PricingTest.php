<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit;

use ArnaudMoncondhuy\Synapse\Capability;
use ArnaudMoncondhuy\Synapse\Currency;
use ArnaudMoncondhuy\Synapse\Editing\KnownModel;
use ArnaudMoncondhuy\Synapse\Exchange;
use ArnaudMoncondhuy\Synapse\Family;
use ArnaudMoncondhuy\Synapse\Gateway\FamilyDialect;
use ArnaudMoncondhuy\Synapse\Money;
use ArnaudMoncondhuy\Synapse\Price;
use ArnaudMoncondhuy\Synapse\Tariff;
use ArnaudMoncondhuy\Synapse\Thinking;
use ArnaudMoncondhuy\Synapse\UnsupportedCapability;
use ArnaudMoncondhuy\Synapse\Usage;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\TokenUsage\TokenUsage;

final class PricingTest extends TestCase
{
    public function testEachCountIsPaidAtItsOwnPrice(): void
    {
        $price = new Price(new \DateTimeImmutable('2026-01-01'), Currency::Usd, input: 1.0, cacheRead: 0.1, cacheWrite: 1.25, output: 10.0);

        $cost = $price->cost(new Usage(input: 1000, cacheRead: 1000, cacheWrite: 1000, output: 100, thinking: 100));

        self::assertSame(1000 + 100 + 1250 + 1000 + 1000, $cost->micros);
        self::assertSame(Currency::Usd, $cost->currency);
    }

    public function testThinkingHasItsOwnPriceWhenTheModelSaysSo(): void
    {
        $price = new Price(new \DateTimeImmutable('2026-01-01'), Currency::Usd, 1.0, 0.0, 0.0, 10.0, thinking: 0.0);

        self::assertSame(0, $price->cost(new Usage(thinking: 1000))->micros);
    }

    public function testATariffAnswersWithThePriceInForceThatDay(): void
    {
        $tariff = new Tariff([
            new Price(new \DateTimeImmutable('2026-07-01'), Currency::Usd, 2.0, 0.0, 0.0, 2.0),
            new Price(new \DateTimeImmutable('2026-01-01'), Currency::Usd, 1.0, 0.0, 0.0, 1.0),
        ]);

        self::assertNull($tariff->at(new \DateTimeImmutable('2025-12-31')));
        self::assertSame(1.0, $tariff->at(new \DateTimeImmutable('2026-06-30 23:59'))?->input);
        self::assertSame(2.0, $tariff->at(new \DateTimeImmutable('2026-07-01'))?->input);
    }

    public function testTwoPricesCannotStartTheSameDay(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new Tariff([
            new Price(new \DateTimeImmutable('2026-01-01'), Currency::Usd, 1.0, 0.0, 0.0, 1.0),
            new Price(new \DateTimeImmutable('2026-01-01'), Currency::Usd, 2.0, 0.0, 0.0, 2.0),
        ]);
    }

    public function testAmountsInTwoCurrenciesOnlyAddUpAfterConversion(): void
    {
        $exchange = new Exchange(Currency::Usd, ['EUR' => 1.1]);
        $euros = Money::of(2.0, Currency::Eur);

        self::assertSame(2_200_000, $exchange->toReference($euros)->micros);

        $this->expectException(\LogicException::class);
        Money::of(1.0, Currency::Usd)->plus($euros);
    }

    public function testGeminiCountsTheCacheInsideTheInput(): void
    {
        $usage = FamilyDialect::usage(Family::Gemini, new TokenUsage(promptTokens: 1000, completionTokens: 50, thinkingTokens: 30, cachedTokens: 800));

        self::assertEquals(new Usage(input: 200, cacheRead: 800, output: 50, thinking: 30), $usage);
    }

    public function testClaudeCountsTheCacheBesideTheInput(): void
    {
        $usage = FamilyDialect::usage(Family::Claude, new TokenUsage(promptTokens: 200, completionTokens: 50, cachedTokens: 900, cacheCreationTokens: 100, cacheReadTokens: 800));

        self::assertEquals(new Usage(input: 200, cacheRead: 800, cacheWrite: 100, output: 50), $usage);
    }

    public function testEachFamilyHearsTheThinkingLevelInItsOwnWords(): void
    {
        self::assertSame(['generationConfig' => ['thinkingConfig' => ['thinkingLevel' => 'medium']]], FamilyDialect::thinkingOptions(Family::Gemini, Thinking::Medium));
        self::assertSame(['thinking' => ['type' => 'adaptive'], 'output_config' => ['effort' => 'low']], FamilyDialect::thinkingOptions(Family::Claude, Thinking::Low));
        self::assertSame(['generationConfig' => ['thinkingConfig' => ['thinkingLevel' => 'minimal']]], FamilyDialect::thinkingOptions(Family::Gemini, Thinking::Minimal));
        self::assertSame(['thinking' => ['type' => 'disabled']], FamilyDialect::thinkingOptions(Family::Claude, Thinking::Minimal), 'un modèle que le catalogue ne connaît pas reçoit la forme la plus répandue');
        self::assertSame(['thinking' => ['type' => 'between_tools'], 'output_config' => ['effort' => 'low']], FamilyDialect::thinkingOptions(Family::Claude, Thinking::Minimal, KnownModel::THINKING_BETWEEN_TOOLS));
    }

    public function testEachWebSearchIsPaidAtItsOwnPrice(): void
    {
        $price = new Price(new \DateTimeImmutable('2026-01-01'), Currency::Usd, 1.0, 0.0, 0.0, 10.0, null, 14.0);

        // 3 recherches à 14 $ les mille, en plus des tokens.
        self::assertSame(42_000 + 1_000, $price->cost(new Usage(input: 1000, searches: 3))->micros);
    }

    public function testClaudeCountsItsSearchesInItsReportAndGeminiInItsAnswer(): void
    {
        self::assertSame(2, FamilyDialect::searches(Family::Claude, new TokenUsage(toolTokens: 2), null));
        self::assertSame(3, FamilyDialect::searches(Family::Gemini, new TokenUsage(toolTokens: 999), ['candidates' => [
            ['groundingMetadata' => ['webSearchQueries' => ['météo Rouen', 'marée Dieppe']]],
            ['groundingMetadata' => ['webSearchQueries' => ['horaires bus']]],
        ]]));
        self::assertSame(0, FamilyDialect::searches(Family::Gemini, null, null));
    }

    public function testEachFamilyIsAskedForWhatItsProviderDoesItself(): void
    {
        self::assertSame(['server_tools' => ['google_search' => true, 'url_context' => true]], FamilyDialect::capabilityOptions(Family::Gemini, 'g', [Capability::WebSearch, Capability::PageReading]));
        self::assertSame(['server_tools' => ['web_search' => true]], FamilyDialect::capabilityOptions(Family::Claude, 'c', [Capability::WebSearch]));
        self::assertSame(['generationConfig' => ['responseModalities' => ['TEXT', 'IMAGE']]], FamilyDialect::capabilityOptions(Family::Gemini, 'g', [Capability::ImageOutput]));
    }

    public function testACapabilityTheModelLacksStopsTheCallBeforeItLeaves(): void
    {
        $this->expectException(UnsupportedCapability::class);
        FamilyDialect::capabilityOptions(Family::Claude, 'claude-test', [Capability::PageReading]);
    }
}
