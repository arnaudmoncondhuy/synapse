<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit;

use ArnaudMoncondhuy\Synapse\Editing\SettingsSchema;
use ArnaudMoncondhuy\Synapse\Pace;
use ArnaudMoncondhuy\Synapse\Role;
use ArnaudMoncondhuy\Synapse\Settings;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\TestPurpose;
use PHPUnit\Framework\TestCase;

/**
 * Les allures que les réglages déclarent, et ce qu'elles changent au modèle d'un fil.
 */
final class PaceSettingsTest extends TestCase
{
    public function testThePacesAreOfferedInTheDeclaredOrderEachNamingARole(): void
    {
        $paces = self::settings()->paces();

        self::assertSame(['rapide', 'precise'], array_map(static fn (Pace $pace): string => $pace->key, $paces));
        self::assertSame(['Rapide', 'Précise'], array_map(static fn (Pace $pace): string => $pace->label, $paces));
        self::assertSame([Role::Light, Role::Strong], array_map(static fn (Pace $pace): Role => $pace->role, $paces));
    }

    public function testAPaceReplacesEvenTheOwnModelOfThePurposeWithTheModelOfItsRole(): void
    {
        $settings = self::settings(['research' => ['model' => 'other']]);
        $day = new \DateTimeImmutable('2026-12-18');

        self::assertSame(['other'], self::names($settings->routesFor(TestPurpose::Research, $day)));
        self::assertSame(['eu-strong'], self::names($settings->routesFor(TestPurpose::Research, $day, 'precise')));
    }

    public function testAPaceNeverTakesAThreadOutOfTheZoneOfItsPurpose(): void
    {
        $settings = self::settings();
        $day = new \DateTimeImmutable('2026-12-18');

        self::assertSame(['eu-strong'], self::names($settings->routesFor(TestPurpose::Chat, $day, 'precise')));
        self::assertSame([], self::names($settings->routesFor(TestPurpose::Chat, $day, 'rapide')), 'le modèle rapide est servi hors d\'Europe : l\'usage gardé en Europe ne l\'essaie pas');
    }

    public function testAModelNamedByTheBenchIsTriedAloneAndOnlyInsideTheZoneOfThePurpose(): void
    {
        $settings = self::settings();
        $day = new \DateTimeImmutable('2026-12-18');

        self::assertSame(['eu-strong'], self::names($settings->routesFor(TestPurpose::Research, $day, 'rapide', false, 'eu-strong')), 'le modèle nommé l\'emporte sur l\'allure, sans repli');
        self::assertSame([], self::names($settings->routesFor(TestPurpose::Chat, $day, null, false, 'global-light')), 'l\'usage gardé en Europe n\'essaie pas un modèle servi ailleurs');
        self::assertSame([], self::names($settings->routesFor(TestPurpose::Research, $day, null, false, 'inconnu')));
    }

    public function testTheQuickPassOfAThreadIsTheOneOfItsPaceOrElseTheOneOfItsPurpose(): void
    {
        $settings = self::settings(['research' => ['quick' => 'light']], ['auto' => ['label' => 'Équilibrée', 'role' => 'strong', 'quick' => 'light']]);
        $day = new \DateTimeImmutable('2026-12-18');

        self::assertSame(Role::Light, $settings->quickFor(TestPurpose::Research));
        self::assertNull($settings->quickFor(TestPurpose::Research, 'precise'), 'une allure sans passage rapide n\'en a pas');
        self::assertSame(Role::Light, $settings->quickFor(TestPurpose::Sorting, 'auto'));
        self::assertNull($settings->quickFor(TestPurpose::Sorting));
        self::assertSame(['global-light'], self::names($settings->routesFor(TestPurpose::Research, $day, null, true)));
        self::assertSame([], self::names($settings->routesFor(TestPurpose::Chat, $day, 'auto', true)), 'le passage rapide garde aussi la zone de l\'usage');
    }

    public function testTheQuickPassMayUseToolsWhenItsPaceOrElseItsPurposeSaysSo(): void
    {
        $settings = self::settings(['research' => ['quick' => 'light', 'quick_tools' => true]], ['auto' => ['label' => 'Équilibrée', 'role' => 'strong', 'quick' => 'light', 'quick_tools' => true]]);

        self::assertTrue($settings->quickToolsFor(TestPurpose::Research));
        self::assertFalse($settings->quickToolsFor(TestPurpose::Research, 'precise'), 'l\'allure du fil décide');
        self::assertTrue($settings->quickToolsFor(TestPurpose::Sorting, 'auto'));
        self::assertFalse($settings->quickToolsFor(TestPurpose::Sorting), 'sans le dire, le passage rapide n\'exécute aucun outil');
    }

    /**
     * @param list<\ArnaudMoncondhuy\Synapse\ModelRoute> $routes
     *
     * @return list<string>
     */
    private static function names(array $routes): array
    {
        return array_map(static fn ($route): string => $route->name, $routes);
    }

    /**
     * @param array<string, array<string, mixed>> $purposes
     * @param array<string, array<string, mixed>> $more
     */
    private static function settings(array $purposes = [], array $more = []): Settings
    {
        $price = [['since' => '2026-01-01', 'currency' => 'USD', 'input' => 1.0, 'output' => 10.0]];

        return Settings::fromDocument(SettingsSchema::normalize([
            'zones' => ['default' => 'any', 'purposes' => ['chat' => 'eu']],
            'roles' => [
                'light' => ['model' => 'global-light'],
                'standard' => ['model' => 'eu-strong'],
                'strong' => ['model' => 'eu-strong'],
            ],
            'models' => [
                'global-light' => ['platform' => 'test.platform', 'family' => 'gemini', 'region' => 'global', 'prices' => $price],
                'eu-strong' => ['platform' => 'test.platform', 'family' => 'gemini', 'region' => 'europe-west4', 'prices' => $price],
                'other' => ['platform' => 'test.platform', 'family' => 'gemini', 'region' => 'global', 'prices' => $price],
            ],
            'purposes' => $purposes,
            'paces' => [
                'rapide' => ['label' => 'Rapide', 'role' => 'light'],
                'precise' => ['label' => 'Précise', 'role' => 'strong'],
                ...$more,
            ],
        ]));
    }
}
