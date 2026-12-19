<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit;

use ArnaudMoncondhuy\Synapse\Capability;
use ArnaudMoncondhuy\Synapse\Editing\SettingsSchema;
use ArnaudMoncondhuy\Synapse\Feature;
use ArnaudMoncondhuy\Synapse\FeatureChoice;
use ArnaudMoncondhuy\Synapse\FeatureMode;
use ArnaudMoncondhuy\Synapse\Features;
use ArnaudMoncondhuy\Synapse\SettingsVersion;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryFeatureChoices;
use ArnaudMoncondhuy\Synapse\Testing\InMemorySettingsStore;
use PHPUnit\Framework\TestCase;

final class FeaturesTest extends TestCase
{
    public function testAFeatureIsOffAlwaysOnOrLeftToEachPersonWhoThenHasHerOwnSwitch(): void
    {
        $choices = new InMemoryFeatureChoices();
        $features = new Features($this->store(['web_search' => 'off', 'openings' => 'choice']), $choices);

        self::assertFalse($features->enabled(Feature::WebSearch, 'anne'), 'désactivée : pour personne');
        self::assertTrue($features->enabled(Feature::Openings, 'anne'), 'au choix : gardée tant qu\'elle ne l\'a pas coupée');

        $choices->choose(new FeatureChoice('anne', Feature::Openings, false, new \DateTimeImmutable()));

        self::assertFalse($features->enabled(Feature::Openings, 'anne'), 'son interrupteur ne vaut que pour elle');
        self::assertTrue($features->enabled(Feature::Openings, 'paul'));
        self::assertSame([['feature' => Feature::Openings, 'enabled' => false]], $features->choosable('anne'), 'seules les fonctions laissées au choix ont un interrupteur');

        $alwaysOn = new Features($this->store(['openings' => 'on']), $choices);
        self::assertTrue($alwaysOn->enabled(Feature::Openings, 'anne'), 'toujours activée : son ancien choix ne compte plus');
        self::assertSame([], $alwaysOn->choosable('anne'));
    }

    public function testTheWordsAPersonReadsNameWakesInitiativesAndSpeakOfALimitNotACeiling(): void
    {
        self::assertSame('Les initiatives de l\'assistant', Feature::Wakes->label());
        self::assertSame('Arrêté par une limite de dépense', \ArnaudMoncondhuy\Synapse\InitiativeOutcome::Braked->label());
        self::assertStringNotContainsString('réveil', mb_strtolower(Feature::Wakes->label()));
    }

    public function testSettingsSavedBeforeFeaturesExistedKeepEveryFeatureOn(): void
    {
        $before = SettingsSchema::normalize(['roles' => [], 'models' => []]);
        unset($before['features']);
        $settings = new SettingsVersion('v1', new \DateTimeImmutable(), 'test', null, $before)->settings();
        $features = new Features(new InMemorySettingsStore(), new InMemoryFeatureChoices());

        foreach (Feature::cases() as $feature) {
            self::assertSame(FeatureMode::On, $settings->featureMode($feature));
            self::assertTrue($features->enabled($feature, 'anne'), 'sans réglages, rien n\'est coupé');
        }
    }

    public function testASwitchedOffFeatureIsTakenOutOfWhatTheCallAsksTheModel(): void
    {
        $choices = new InMemoryFeatureChoices();
        $choices->choose(new FeatureChoice('anne', Feature::WebSearch, false, new \DateTimeImmutable()));
        $features = new Features($this->store(['web_search' => 'choice']), $choices);

        self::assertSame([], $features->allowed([Capability::WebSearch], 'anne'));
        self::assertSame([Capability::WebSearch], $features->allowed([Capability::WebSearch], 'paul'));
        self::assertSame([Capability::WebSearch], $features->allowed([Capability::WebSearch], null), 'un appel au nom de personne garde ce que l\'application demande');
    }

    public function testAToolIsOfferedUnlessTheAdminSwitchedItOffAndNamingNoToolSwitchesNothingOff(): void
    {
        $store = new InMemorySettingsStore();
        $store->add(new SettingsVersion('v1', new \DateTimeImmutable(), 'test', null, SettingsSchema::normalize(['roles' => [], 'models' => [], 'tools' => ['generate_image' => 'off', 'remember' => 'on']])));
        $features = new Features($store, new InMemoryFeatureChoices());

        self::assertFalse($features->toolOn('generate_image'));
        self::assertTrue($features->toolOn('remember'));
        self::assertTrue($features->toolOn('find_free_slots'), 'une action que les réglages ne nomment pas est proposée');
        self::assertTrue(new Features(new InMemorySettingsStore(), new InMemoryFeatureChoices())->toolOn('generate_image'), 'sans réglages, rien n\'est coupé');
    }

    public function testAToolSettingOtherThanOnOrOffIsRefused(): void
    {
        $this->expectException(\Throwable::class);

        SettingsSchema::normalize(['roles' => [], 'models' => [], 'tools' => ['generate_image' => 'choice']]);
    }

    /**
     * @param array<string, string> $features
     */
    private function store(array $features): InMemorySettingsStore
    {
        $store = new InMemorySettingsStore();
        $store->add(new SettingsVersion('v1', new \DateTimeImmutable(), 'test', null, SettingsSchema::normalize(['roles' => [], 'models' => [], 'features' => $features])));

        return $store;
    }
}
