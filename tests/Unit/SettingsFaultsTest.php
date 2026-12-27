<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit;

use ArnaudMoncondhuy\Synapse\Editing\SettingsFaults;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\IntPurpose;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\TestPurpose;
use PHPUnit\Framework\TestCase;

final class SettingsFaultsTest extends TestCase
{
    public function testACompleteConfigurationHasNoFault(): void
    {
        self::assertSame([], self::faultsOf(self::config()));
    }

    public function testEveryRoleAPurposeAsksForMustBeHeldByAModel(): void
    {
        $config = self::config();
        unset($config['roles']['strong']);

        self::assertStringContainsString('« research » demande le niveau « strong »', implode("\n", self::faultsOf($config)));
    }

    public function testARoleMustNameADeclaredModel(): void
    {
        $config = self::config();
        $config['roles']['light']['model'] = 'inconnu';

        self::assertStringContainsString('le modèle « inconnu », qui n\'est pas déclaré', implode("\n", self::faultsOf($config)));
    }

    public function testAModelWithoutPriceIsRefused(): void
    {
        $config = self::config();
        $config['models']['gemini']['prices'] = [];

        self::assertStringContainsString('n\'a aucun prix', implode("\n", self::faultsOf($config)));
    }

    public function testAPriceInACurrencyWithoutRateIsRefused(): void
    {
        $config = self::config();
        $config['exchange_rates'] = [];

        self::assertStringContainsString('payé en EUR, et aucun taux', implode("\n", self::faultsOf($config)));
    }

    public function testACeilingMustAimAtADeclaredPurpose(): void
    {
        $config = self::config();
        $config['ceilings']['purposes'] = ['inconnu' => 1.0];

        self::assertStringContainsString('vise l\'usage « inconnu »', implode("\n", self::faultsOf($config)));
    }

    public function testPurposesMustBeAnEnumWithTextValues(): void
    {
        self::assertStringContainsString('n\'en est pas une', implode("\n", SettingsFaults::ofPurposes(\stdClass::class)));
        self::assertStringContainsString('doit avoir une valeur en texte', implode("\n", SettingsFaults::ofPurposes(IntPurpose::class)));
        self::assertSame([], SettingsFaults::ofPurposes(TestPurpose::class));
    }

    public function testAModelMustGoThroughAPlatformTheApplicationPluggedIn(): void
    {
        $config = self::config();
        $config['models']['claude']['platform'] = 'ai.platform.inconnue';

        self::assertStringContainsString('« ai.platform.inconnue », que l\'application n\'a pas branchée', implode("\n", self::faultsOf($config)));
    }

    public function testTwoPricesOfAModelCannotStartTheSameDay(): void
    {
        $config = self::config();
        $config['models']['gemini']['prices'][] = $config['models']['gemini']['prices'][0];

        self::assertStringContainsString('Deux prix du modèle « gemini » commencent le 2026-01-01', implode("\n", self::faultsOf($config)));
    }

    public function testEveryFaultIsReportedAtOnce(): void
    {
        $config = self::config();
        unset($config['roles']['strong']);
        $config['exchange_rates'] = [];

        self::assertCount(2, self::faultsOf($config));
    }

    /**
     * Les données d'un usage restent en Europe tant que les réglages n'autorisent pas mieux : un
     * modèle servi ailleurs est refusé, même en repli, et le refus dit comment en sortir.
     */
    public function testAPurposeKeptInEuropeRefusesAModelServedElsewhereEvenAsAFallback(): void
    {
        $config = self::config();
        $config['zones'] = ['default' => 'eu', 'purposes' => ['sorting' => 'any', 'research' => 'any']];
        $config['roles']['standard']['fallbacks'] = ['gemini'];

        $faults = implode("\n", self::faultsOf($config));

        self::assertStringContainsString('L\'usage « chat » garde ses données en Europe, et le modèle « gemini » de son niveau « standard » est servi depuis « global »', $faults);
        self::assertStringNotContainsString('« gemini-eu »', $faults);
        self::assertStringNotContainsString('« sorting »', $faults);
    }

    public function testAPaceMustNameARoleThatAModelHoldsAndAShortKey(): void
    {
        $config = self::config();
        unset($config['roles']['light']);
        $config['paces'] = ['rapide' => ['label' => 'Rapide', 'role' => 'light'], str_repeat('x', 33) => ['label' => 'Longue', 'role' => 'strong']];

        $faults = implode("\n", self::faultsOf($config));

        self::assertStringContainsString('L\'allure « rapide » demande le niveau « light », qu\'aucun modèle ne tient.', $faults);
        self::assertStringContainsString('compte plus de 32 octets', $faults);
    }

    public function testAQuickPassMustNameARoleThatAModelHolds(): void
    {
        $config = self::config();
        unset($config['roles']['light']);
        $config['purposes'] = ['chat' => ['model' => null, 'fallbacks' => [], 'thinking' => null, 'rounds' => null, 'answer' => null, 'quick' => 'light']];
        $config['paces'] = ['auto' => ['label' => 'Équilibrée', 'role' => 'strong', 'quick' => 'light']];

        $faults = implode("\n", self::faultsOf($config));

        self::assertStringContainsString('Le passage rapide de l\'usage « chat » demande le niveau « light »', $faults);
        self::assertStringContainsString('Le passage rapide de l\'allure « auto » demande le niveau « light »', $faults);
    }

    public function testARegionNobodySaidIsNotEurope(): void
    {
        $config = self::config();
        $config['zones'] = ['default' => 'eu', 'purposes' => []];

        self::assertStringContainsString('le modèle « claude » de son niveau « strong » est servi depuis une région non dite', implode("\n", self::faultsOf($config)));
    }

    public function testAZoneMustAimAtADeclaredPurpose(): void
    {
        $config = self::config();
        $config['zones']['purposes'] = ['inconnu' => 'any'];

        self::assertStringContainsString('Une zone vise l\'usage « inconnu »', implode("\n", self::faultsOf($config)));
    }

    public function testAFallbackMustNameADeclaredModelOnlyOnce(): void
    {
        $config = self::config();
        $config['roles']['light']['fallbacks'] = ['absent', 'gemini'];

        $faults = implode("\n", self::faultsOf($config));

        self::assertStringContainsString('Le niveau « light » nomme le modèle « absent », qui n\'est pas déclaré', $faults);
        self::assertStringContainsString('Le niveau « light » nomme deux fois le même modèle', $faults);
    }

    public function testAModelOfARegionalPlatformMustSayItsRegion(): void
    {
        $config = self::config();
        $config['models']['claude']['platform'] = 'ai.platform.vertexai';

        self::assertStringContainsString('Le modèle « claude » passe par la plateforme régionale « ai.platform.vertexai » sans dire sa région', implode("\n", SettingsFaults::of($config, TestPurpose::class, ['ai.platform.vertexai', 'ai.platform.vertexai_eu'], ['ai.platform.vertexai'])));
    }

    public function testARegionThatIsNotOneIsRefusedWhenSaved(): void
    {
        foreach (['europe-west9.pirate.example#' => true, 'europe-west4' => false, 'EU' => false] as $region => $refused) {
            $config = self::config();
            $config['models']['gemini']['region'] = $region;
            $faults = implode("\n", SettingsFaults::of($config, TestPurpose::class, ['ai.platform.vertexai', 'ai.platform.vertexai_eu', 'ai.platform.anthropic'], ['ai.platform.vertexai']));

            self::assertSame($refused, str_contains($faults, 'une région qui n\'en est pas une'), $region);
        }
    }

    public function testARoleWhoseModelsAreAllRetiredIsRefused(): void
    {
        $config = self::config();
        $config['models']['claude']['retires'] = '2026-12-01';
        $config['models']['gemini']['retires'] = '2027-06-01';
        $config['roles']['strong']['fallbacks'] = ['gemini'];

        self::assertSame([], SettingsFaults::of($config, TestPurpose::class, ['ai.platform.vertexai', 'ai.platform.vertexai_eu', 'ai.platform.anthropic'], [], new \DateTimeImmutable('2026-12-17')));

        $config['roles']['strong']['fallbacks'] = [];

        self::assertStringContainsString('Tous les modèles du niveau « strong » sont retirés', implode("\n", SettingsFaults::of($config, TestPurpose::class, ['ai.platform.vertexai', 'ai.platform.vertexai_eu', 'ai.platform.anthropic'], [], new \DateTimeImmutable('2026-12-17'))));
    }

    public function testAModelRetiringWithinAMonthIsAnnouncedAndARetiredOneIsToldToLeave(): void
    {
        $config = self::config();
        $config['models']['gemini']['retires'] = '2027-01-10';
        $config['models']['claude']['retires'] = '2026-12-01';
        $config['models']['gemini-eu']['retires'] = '2027-05-01';

        $warnings = implode("\n", SettingsFaults::warnings($config, new \DateTimeImmutable('2026-12-17')));

        self::assertStringContainsString('Le modèle « gemini » sera retiré le 2027-01-10', $warnings);
        self::assertStringContainsString('Le modèle « claude » est retiré depuis le 2026-12-01', $warnings);
        self::assertStringNotContainsString('gemini-eu', $warnings);
    }

    public function testAModelWhoseSearchesAreCountedAtZeroIsNamedWithThePriceTheCatalogKnows(): void
    {
        $today = new \DateTimeImmutable('2026-12-26');
        $price = ['since' => '2026-01-01', 'currency' => 'USD', 'input' => 0.3, 'output' => 2.5, 'search' => 0.0];
        $config = self::config();
        $config['models']['gemini'] = ['model' => 'gemini-3.5-flash-lite', 'prices' => [$price]] + $config['models']['gemini'];
        $warnings = static fn (array $config): string => implode("\n", SettingsFaults::warnings($config, $today));

        self::assertStringContainsString('Les recherches sur internet de « gemini » (14 USD) se comptent à zéro', $warnings($config));

        $config['models']['gemini']['prices'][] = ['since' => '2026-06-01', 'search' => 14.0] + $price;
        self::assertStringNotContainsString('se comptent à zéro', $warnings($config), 'le prix en vigueur les compte');

        $config['models']['gemini']['prices'][] = ['since' => '2027-06-01'] + $price;
        self::assertStringNotContainsString('se comptent à zéro', $warnings($config), 'un prix à venir ne compte pas encore');

        $config['models']['gemini']['prices'] = [$price];
        $config['models']['gemini']['model'] = 'un-modele-inconnu';
        self::assertStringNotContainsString('se comptent à zéro', $warnings($config), 'le catalogue ne connaît pas ce modèle');
    }

    public function testAModelWhosePriceIsAllZeroIsNotBlamedForItsFreeSearches(): void
    {
        $config = self::config();
        $config['models']['gemini'] = ['model' => 'gemini-3.5-flash-lite', 'prices' => [['since' => '2026-01-01', 'currency' => 'USD', 'input' => 0.0, 'output' => 0.0]]] + $config['models']['gemini'];

        self::assertStringNotContainsString('se comptent à zéro', implode("\n", SettingsFaults::warnings($config, new \DateTimeImmutable('2026-12-26'))), 'un forfait déjà payé ne coûte rien de plus par recherche');
    }

    /**
     * @param array<string, mixed> $config
     *
     * @return list<string>
     */
    private static function faultsOf(array $config): array
    {
        return SettingsFaults::of($config, TestPurpose::class, ['ai.platform.vertexai', 'ai.platform.vertexai_eu', 'ai.platform.anthropic']);
    }

    /**
     * @return array<string, mixed>
     */
    private static function config(): array
    {
        $price = static fn (string $currency): array => ['since' => '2026-01-01', 'currency' => $currency, 'input' => 1.0, 'cache_read' => 0.1, 'cache_write' => 0.0, 'output' => 10.0, 'thinking' => null];

        return [
            'currency' => 'USD',
            'exchange_rates' => ['EUR' => 1.1],
            'zones' => ['default' => 'any', 'purposes' => []],
            'roles' => [
                'light' => ['model' => 'gemini', 'thinking' => 'low'],
                'standard' => ['model' => 'gemini-eu', 'thinking' => null],
                'strong' => ['model' => 'claude', 'thinking' => 'high'],
            ],
            'models' => [
                'gemini' => ['platform' => 'ai.platform.vertexai', 'family' => 'gemini', 'region' => 'global', 'prices' => [$price('USD')]],
                'gemini-eu' => ['platform' => 'ai.platform.vertexai_eu', 'family' => 'gemini', 'region' => 'eu', 'prices' => [$price('EUR')]],
                'claude' => ['platform' => 'ai.platform.anthropic', 'family' => 'claude', 'region' => null, 'prices' => [$price('USD')]],
            ],
            'ceilings' => ['daily' => 3.0, 'purposes' => ['sorting' => 1.0]],
        ];
    }
}
