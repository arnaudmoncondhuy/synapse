<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit;

use ArnaudMoncondhuy\Synapse\Bridge\Report\DailyReport;
use ArnaudMoncondhuy\Synapse\Bridge\Web\AdminScreen;
use ArnaudMoncondhuy\Synapse\Currency;
use ArnaudMoncondhuy\Synapse\Money;
use PHPUnit\Framework\TestCase;

final class MoneyDisplayTest extends TestCase
{
    public function testAnAmountKeepsTwoDecimalsFromOneUnitAndTwoTellingDigitsBelow(): void
    {
        $shown = static fn (int $micros): string => DailyReport::money([new Money($micros, Currency::Usd)]);

        self::assertSame('1,50 USD', $shown(1_500_000));
        self::assertSame('0,25 USD', $shown(250_000));
        self::assertSame('0,0030 USD', $shown(3_000));
        self::assertSame('0,0021 USD', $shown(2_100));
        self::assertSame('0,000072 USD', $shown(72));
        self::assertSame('0,00 USD', $shown(0));
        self::assertSame('0,000100 USD', DailyReport::money([new Money(100, Currency::Usd)], 6), 'un nombre fixe de décimales l\'emporte');
    }

    public function testAFailedCallSaysWhyInPlainWordsAndKeepsItsCode(): void
    {
        self::assertSame(['reason' => 'Le quota du fournisseur est atteint', 'code' => 'rate_limited'], AdminScreen::reason('rate_limited'));
        self::assertSame('Une limite de dépense a retenu l\'appel', AdminScreen::reason('refused')['reason']);
        self::assertSame(['reason' => 'Une erreur imprévue', 'code' => 'TransportException'], AdminScreen::reason('TransportException'));
        self::assertStringContainsString('l\'onglet « Préréglages »', AdminScreen::reason('UnsupportedCapability')['reason'], 'un modèle qui ne sait pas faire dit où en changer');
        self::assertStringNotContainsString('imprévue', AdminScreen::reason('NotNormalizableValueException')['reason']);
    }
}
