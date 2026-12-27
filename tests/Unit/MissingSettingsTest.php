<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit;

use ArnaudMoncondhuy\Synapse\Editing\MissingSettings;
use ArnaudMoncondhuy\Synapse\Editing\SettingsSchema;
use ArnaudMoncondhuy\Synapse\SettingsVersion;
use PHPUnit\Framework\TestCase;

/**
 * L'ajout de ce qui manque : ce que le fichier a de plus arrive, ce qui a été réglé à l'écran reste,
 * et ce qu'on a retiré à la main ne revient pas.
 */
final class MissingSettingsTest extends TestCase
{
    private const array PRICE = [['since' => '2026-01-01', 'currency' => 'USD', 'input' => 1.0, 'output' => 1.0]];

    public function testWhatTheFileAddsArrivesAndWhatWasSetOnTheScreenStays(): void
    {
        $first = self::version('v1', 'console:deploy', self::file());
        $screen = self::version('v2', 'compte-7', array_replace_recursive(self::file(), ['roles' => ['standard' => ['model' => 'b']], 'ceilings' => ['daily' => 9.0]]));
        $file = array_replace_recursive(self::file(), [
            'presets' => ['econome' => ['label' => 'Économe', 'model' => 'a']],
            'models' => ['c' => self::model()],
            'purposes' => ['chat' => ['preset' => 'econome']],
            'ceilings' => ['daily' => 2.0],
        ]);

        $merged = MissingSettings::merge($file, $screen->document, [$screen, $first]);

        self::assertSame(['models.c', 'presets.econome', 'purposes.chat'], $merged['added']);
        self::assertSame('b', $merged['document']['roles']['standard']['model'], 'le modèle choisi à l\'écran reste');
        self::assertSame(9.0, $merged['document']['ceilings']['daily'], 'le plafond réglé à l\'écran reste');
        self::assertSame('econome', $merged['document']['purposes']['chat']['preset']);
    }

    public function testWhatWasRemovedByHandDoesNotComeBack(): void
    {
        $withC = array_replace_recursive(self::file(), ['models' => ['c' => self::model()]]);
        $first = self::version('v1', 'console:deploy', $withC);
        $removed = self::file();
        $screen = self::version('v2', 'compte-7', $removed);

        $merged = MissingSettings::merge($withC, $screen->document, [$screen, $first]);

        self::assertSame([], $merged['added']);
    }

    public function testACutTheFileAddsArrivesWhileAProtectionSwitchedBackOnByHandStaysOn(): void
    {
        $file = ['protections' => ['contacts' => 'off', 'private_search' => 'off']];
        $history = [
            self::version('2', 'compte-7', []),
            self::version('1', 'compte-7', ['protections' => ['contacts' => 'off']]),
        ];

        $merged = MissingSettings::merge($file, [], $history);

        self::assertSame(['protections' => ['private_search' => 'off']], $merged['document']);
        self::assertSame(['protections.private_search'], $merged['added']);
        self::assertSame([], MissingSettings::merge(['protections' => ['contacts' => 'off']], [], $history)['document']);
    }

    public function testTheOptionToRunCodeCutInTheFileArrivesUnlessItWasSwitchedBackOnByHand(): void
    {
        $file = ['features' => ['run_code' => 'off']];
        $current = ['features' => ['voice' => 'on']];
        $version = static fn (array $document): SettingsVersion => new SettingsVersion('1', new \DateTimeImmutable('2026-12-21'), 'compte-7', null, $document);

        self::assertSame(['features.run_code'], MissingSettings::merge($file, $current, [$version($current)])['added']);
        self::assertSame($current, MissingSettings::merge($file, $current, [$version($current), $version($file)])['document']);
        self::assertSame($current, MissingSettings::merge(['features' => ['run_code' => 'on']], $current, [$version($current)])['document']);
    }

    public function testTheOptionToReadPagesCutInTheFileArrivesUnlessItWasSwitchedBackOnByHand(): void
    {
        $file = ['features' => ['browse_web' => 'off']];
        $current = ['features' => ['voice' => 'on']];
        $version = static fn (array $document): SettingsVersion => new SettingsVersion('1', new \DateTimeImmutable('2026-12-21'), 'compte-7', null, $document);

        self::assertSame(['features.browse_web'], MissingSettings::merge($file, $current, [$version($current)])['added']);
        self::assertSame($current, MissingSettings::merge($file, $current, [$version($current), $version($file)])['document']);
        self::assertSame($current, MissingSettings::merge(['features' => ['browse_web' => 'on']], $current, [$version($current)])['document']);
    }

    public function testTheFallbacksOfAPresetGrowOnlyWhenNobodyChangedThemByHand(): void
    {
        $first = self::version('v1', 'console:deploy', self::file());
        $file = array_replace_recursive(self::file(), ['roles' => ['light' => ['fallbacks' => ['b', 'c']]], 'models' => ['c' => self::model()]]);

        $merged = MissingSettings::merge($file, $first->document, [$first]);
        self::assertContains('roles.light.fallbacks', $merged['added']);
        self::assertSame(['b', 'c'], $merged['document']['roles']['light']['fallbacks'], 'la liste s\'allonge : le même modèle, les mêmes premiers secours');

        $cleared = self::file();
        $cleared['roles']['light']['fallbacks'] = [];
        $screen = self::version('v2', 'compte-7', $cleared);
        $merged = MissingSettings::merge($file, $screen->document, [$screen, $first]);
        self::assertNotContains('roles.light.fallbacks', $merged['added'], 'un secours retiré à l\'écran ne revient pas');

        $moved = self::version('v2', 'compte-7', array_replace_recursive(self::file(), ['roles' => ['light' => ['model' => 'b', 'fallbacks' => ['b']]]]));
        self::assertNotContains('roles.light.fallbacks', MissingSettings::merge($file, $moved->document, [$moved, $first])['added'], 'un autre modèle choisi garde ses secours');
    }

    /**
     * @return array<string, mixed>
     */
    private static function file(): array
    {
        return [
            'roles' => ['light' => ['model' => 'a', 'fallbacks' => ['b']], 'standard' => ['model' => 'a'], 'strong' => ['model' => 'a']],
            'models' => ['a' => self::model(), 'b' => self::model()],
            'ceilings' => ['daily' => 1.0],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function model(): array
    {
        return ['platform' => 'p', 'family' => 'gemini', 'prices' => self::PRICE];
    }

    /**
     * @param array<string, mixed> $document
     */
    private static function version(string $id, string $author, array $document): SettingsVersion
    {
        return new SettingsVersion($id, new \DateTimeImmutable('2026-12-21'), $author, null, SettingsSchema::normalize($document));
    }
}
