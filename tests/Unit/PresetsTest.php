<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit;

use ArnaudMoncondhuy\Synapse\Editing\Declaration;
use ArnaudMoncondhuy\Synapse\Editing\SettingsFaults;
use ArnaudMoncondhuy\Synapse\Editing\SettingsSchema;
use ArnaudMoncondhuy\Synapse\Settings;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\PresetTestPurpose;
use ArnaudMoncondhuy\Synapse\Thinking;
use PHPUnit\Framework\TestCase;

/**
 * Les préréglages qu'une application ajoute aux trois de départ : une tâche ou un étage les nomme,
 * dans le code ou dans les réglages, et les réglages d'avant, qui n'en ont pas, servent comme avant.
 */
final class PresetsTest extends TestCase
{
    private const array PRICE = [['since' => '2026-01-01', 'currency' => 'USD', 'input' => 1.0, 'output' => 1.0]];

    public function testATaskOrAStageServedByAPresetTakesItsModelFallbacksAndThinking(): void
    {
        $settings = self::settings();

        self::assertSame(['flash', 'haiku'], self::names($settings, PresetTestPurpose::Sorting));
        self::assertSame('econome', $settings->presetOf(PresetTestPurpose::Sorting));
        self::assertNull($settings->startingPresetOf(PresetTestPurpose::Sorting));
        self::assertSame(['opus'], self::names($settings, PresetTestPurpose::Wake, 'thinking'), 'le préréglage du code passe avant le niveau de l\'étage');
        self::assertSame(Thinking::High, $settings->routeFor(PresetTestPurpose::Wake, 'thinking')?->thinking);
        self::assertSame(['flash'], self::names($settings, PresetTestPurpose::Wake, 'triage'));
        self::assertSame(['sonnet'], self::names($settings, PresetTestPurpose::Chat));
        self::assertSame(['econome' => 'Économe', 'precis' => 'Précis'], $settings->presets());
    }

    public function testTheSettingsNameAnotherPresetForATaskOrAStage(): void
    {
        $settings = self::settings(['chat' => ['preset' => 'econome', 'stages' => []], 'wake' => ['stages' => ['thinking' => ['role' => 'light']]]]);

        self::assertSame(['flash', 'haiku'], self::names($settings, PresetTestPurpose::Chat));
        self::assertSame(['flash'], self::names($settings, PresetTestPurpose::Wake, 'thinking'), 'un réglage de l\'étage passe avant le code');
    }

    public function testAPresetTheSettingsDoNotDeclareLeavesTheTaskOnItsStartingPreset(): void
    {
        $document = self::document();
        unset($document['presets']);
        $settings = Settings::fromDocument(SettingsSchema::normalize($document));

        self::assertSame(['sonnet'], self::names($settings, PresetTestPurpose::Sorting), 'des réglages d\'avant les préréglages servent comme avant');
        self::assertSame(['opus'], self::names($settings, PresetTestPurpose::Wake, 'thinking'));
        self::assertSame([], SettingsFaults::of(SettingsSchema::normalize($document), PresetTestPurpose::class, ['p']));
    }

    public function testAPresetMustHaveItsOwnNameDeclaredModelsAndATaskMustNameADeclaredOne(): void
    {
        $document = self::document(['chat' => ['preset' => 'absent']]);
        $document['presets']['standard'] = ['label' => 'Doublon', 'model' => 'sonnet'];
        $document['presets']['vide'] = ['label' => 'Vide', 'model' => 'nulle-part'];

        $faults = SettingsFaults::of(SettingsSchema::normalize($document), PresetTestPurpose::class, ['p']);

        self::assertContains('Le préréglage « standard » porte le nom d\'un préréglage de départ : en choisir un autre.', $faults);
        self::assertContains('L\'usage « chat » nomme le préréglage « absent », que les réglages ne déclarent pas sous presets.', $faults);
        self::assertNotEmpty(array_filter($faults, static fn (string $fault): bool => str_contains($fault, '« nulle-part »')));
    }

    public function testTheDeclarationRefusesAPresetTheCodeNamesAndTheFileDoesNotDeclare(): void
    {
        $file = self::document(['sorting' => [], 'wake' => [], 'chat' => []]);
        $today = new \DateTimeImmutable('2026-12-21');

        self::assertSame([], Declaration::check($file, PresetTestPurpose::class, ['p'], [], $today)['faults']);

        unset($file['presets']['precis'], $file['presets']['econome']);
        $faults = Declaration::check($file, PresetTestPurpose::class, ['p'], [], $today)['faults'];

        self::assertContains('L\'usage « sorting » demande dans le code le préréglage « econome », que la déclaration ne déclare pas sous presets.', $faults);
        self::assertContains('L\'étage « thinking » de l\'usage « wake » demande dans le code le préréglage « precis », que la déclaration ne déclare pas sous presets.', $faults);
    }

    /**
     * @param array<string, mixed> $purposes
     *
     * @return array<string, mixed>
     */
    private static function document(array $purposes = []): array
    {
        $model = static fn (string $id): array => ['model' => $id, 'platform' => 'p', 'family' => str_starts_with($id, 'gemini') ? 'gemini' : 'claude', 'prices' => self::PRICE];

        return [
            'zones' => ['default' => 'any'],
            'roles' => ['light' => ['model' => 'flash'], 'standard' => ['model' => 'sonnet'], 'strong' => ['model' => 'opus']],
            'presets' => [
                'econome' => ['label' => 'Économe', 'model' => 'flash', 'fallbacks' => ['haiku']],
                'precis' => ['label' => 'Précis', 'model' => 'opus', 'thinking' => 'high'],
            ],
            'models' => ['flash' => $model('gemini-3.8-flash'), 'haiku' => $model('claude-haiku-4-5'), 'sonnet' => $model('claude-sonnet-4-5'), 'opus' => $model('claude-opus-4-5')],
            'purposes' => $purposes,
        ];
    }

    /**
     * @param array<string, mixed> $purposes
     */
    private static function settings(array $purposes = []): Settings
    {
        $document = SettingsSchema::normalize(self::document($purposes));
        self::assertSame([], SettingsFaults::of($document, PresetTestPurpose::class, ['p']));

        return Settings::fromDocument($document);
    }

    /**
     * @return list<string>
     */
    private static function names(Settings $settings, PresetTestPurpose $purpose, ?string $stage = null): array
    {
        return array_map(static fn ($route): string => $route->name, $settings->routesFor($purpose, new \DateTimeImmutable('2026-12-21'), stage: $stage));
    }
}
