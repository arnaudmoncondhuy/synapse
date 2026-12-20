<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit\Schedule;

use ArnaudMoncondhuy\Synapse\Schedule\Timing;
use ArnaudMoncondhuy\Synapse\Trigger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * L'heure des tâches : la fréquence dite en clair et le prochain passage, dans le fuseau de
 * l'application.
 */
final class TimingTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function expressions(): iterable
    {
        yield 'chaque nuit' => ['5 0 * * *', 'chaque jour à 0 h 05'];
        yield 'toutes les cinq minutes' => ['*/5 * * * *', 'toutes les 5 minutes'];
        yield 'en décalé' => ['7-59/15 * * * *', 'toutes les 15 minutes, aux minutes 7, 22, 37 et 52'];
        yield 'chaque heure' => ['58 * * * *', 'chaque heure, à la minute 58'];
        yield 'chaque minute' => ['* * * * *', 'chaque minute'];
        yield 'en semaine' => ['30 8 * * 1-5', 'du lundi au vendredi à 8 h 30'];
        yield 'raccourci' => ['@daily', 'chaque jour à 0 h 00'];
    }

    #[DataProvider('expressions')]
    public function testACronExpressionIsSaidInEverydayWords(string $expression, string $said): void
    {
        self::assertSame($said, Timing::cron(Trigger::cron($expression)->cron ?? ''));
    }

    public function testTheNextPassIsReadInTheZoneOfTheApplication(): void
    {
        $timing = new Timing(new \DateTimeZone('Europe/Paris'));
        $now = new \DateTimeImmutable('2026-12-20 08:00:00', new \DateTimeZone('UTC'));

        $next = $timing->next(Trigger::cron('5 0 * * *'), $now);

        self::assertSame('2026-12-20 23:05', $next?->format('Y-m-d H:i'), '0 h 05 à Paris, 23 h 05 en temps universel');
        self::assertSame('demain à 0 h 05', $timing->moment($next, $now));
        self::assertSame('aujourd\'hui à 9 h 05', $timing->moment($timing->next(Trigger::cron('*/5 * * * *'), $now) ?? $now, $now));
        self::assertNull($timing->next(Trigger::event('App\\Message\\NoteWritten', 'quand une note est écrite'), $now));
    }

    public function testAnIntervalFollowsAGridAndSkipsWhatWasMissed(): void
    {
        $timing = new Timing(new \DateTimeZone('Europe/Paris'));
        $now = new \DateTimeImmutable('2026-12-20 08:00:00', new \DateTimeZone('UTC'));

        self::assertSame('2026-12-20 12:00', $timing->next(Trigger::every('PT6H'), $now)?->setTimezone($timing->zone)->format('Y-m-d H:i'));
        self::assertSame('toutes les 6 heures', Timing::interval('PT6H'));
        self::assertSame('chaque jour', Timing::interval('P1D'));
        self::assertSame('2026-12-20 14:00', $timing->following(new \DateTimeImmutable('2026-12-19 20:00:00', new \DateTimeZone('UTC')), 'PT6H', $now)->format('Y-m-d H:i'));
    }

    public function testAnUnreadableTriggerIsRefusedWhenItIsWritten(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        Trigger::every('PT30S');
    }
}
