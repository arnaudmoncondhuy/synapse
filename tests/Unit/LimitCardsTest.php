<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit;

use ArnaudMoncondhuy\Synapse\Bridge\Web\LimitCards;
use PHPUnit\Framework\TestCase;

final class LimitCardsTest extends TestCase
{
    public function testTheCardOfTheMonthNamesTheTwentyWhoSpentTheMostAndCountsTheOthers(): void
    {
        $shares = new \ReflectionMethod(LimitCards::class, 'shares');
        $spent = [];

        for ($person = 1; $person <= 22; ++$person) {
            $spent['p'.$person] = (float) (30 - $person);
        }

        self::assertStringEndsWith('p20 : 10,00 USD, et 2 autres.', $shares->invoke(null, $spent, 'USD'));
        self::assertStringEndsWith('p20 : 10,00 USD, et 1 autre.', $shares->invoke(null, \array_slice($spent, 0, 21, true), 'USD'));
        self::assertSame('Aucune dépense.', $shares->invoke(null, [], 'USD'));
    }

    public function testTheMonthOfTheLimitsStartsAgainOnTheFirstReadInTheZoneOfTheApplication(): void
    {
        $paris = new \DateTimeZone('Europe/Paris');

        self::assertSame('le 1er à minuit', LimitCards::monthResetAt(new \DateTimeImmutable('2026-12-31 12:00:00', $paris), $paris));
        self::assertSame('le 1er à 1 h 00', LimitCards::monthResetAt(new \DateTimeImmutable('2026-12-21 12:00:00', new \DateTimeZone('UTC')), $paris));
        self::assertSame('le 31 à 19 h 00', LimitCards::monthResetAt(new \DateTimeImmutable('2026-12-21 12:00:00', new \DateTimeZone('UTC')), new \DateTimeZone('America/New_York')));
    }

    public function testAGaugeIsOrangeFromSeventyPercentAndRedFromNinety(): void
    {
        self::assertSame(['percent' => 69, 'tone' => 'accent'], LimitCards::gauge(0.69, 1.0));
        self::assertSame(['percent' => 70, 'tone' => 'warning'], LimitCards::gauge(7, 10));
        self::assertSame(['percent' => 90, 'tone' => 'danger'], LimitCards::gauge(0.9, 1.0));
        self::assertSame(['percent' => 100, 'tone' => 'danger'], LimitCards::gauge(3, 2), 'une part au-delà de la limite reste à 100');
        self::assertSame(['percent' => 100, 'tone' => 'danger'], LimitCards::gauge(0, 0), 'une limite nulle est toute prise');
    }

    public function testTheForecastWarnsOnlyWhenTheDaysPaceReachesTheLimitBeforeMidnight(): void
    {
        $noon = new \DateTimeImmutable('2026-12-21 12:00:00');

        self::assertSame('Attention : à ce rythme, l\'assistant atteindra la limite du jour vers 18 h 00, avant la réinitialisation à minuit.', LimitCards::forecast(2.0, 3.0, $noon, 'l\'assistant'), 'deux tiers pris en douze heures : la limite tombe à 18 h');
        self::assertNull(LimitCards::forecast(1.0, 3.0, $noon, 'l\'assistant'), 'un tiers pris à midi : la limite n\'est pas atteinte avant minuit');
        self::assertNull(LimitCards::forecast(0.0, 3.0, $noon, 'l\'assistant'), 'rien de pris, rien à prévoir');
        self::assertSame('La limite du jour est atteinte : les appels reprennent à minuit.', LimitCards::forecast(3.0, 3.0, $noon, 'l\'assistant'));
    }

    public function testTheResetOfTheLimitsDayIsSaidInTheApplicationsTimeZone(): void
    {
        $paris = new \DateTimeZone('Europe/Paris');
        $utc = new \DateTimeImmutable('2026-12-21 12:00:00', new \DateTimeZone('UTC'));

        self::assertSame('minuit', LimitCards::resetAt(new \DateTimeImmutable('2026-12-21 12:00:00', $paris), $paris), 'une horloge à l\'heure de Paris recommence le jour à minuit à Paris');
        self::assertSame('1 h 00', LimitCards::resetAt($utc, $paris), 'une horloge en UTC recommence le jour à 1 h 00 à Paris, en hiver');
        self::assertSame('Attention : à ce rythme, l\'assistant atteindra la limite du jour vers 19 h 00, avant la réinitialisation à 1 h 00.', LimitCards::forecast(2.0, 3.0, $utc, 'l\'assistant', $paris));
    }
}
