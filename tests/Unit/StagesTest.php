<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit;

use ArnaudMoncondhuy\Synapse\CallContext;
use ArnaudMoncondhuy\Synapse\CallRecord;
use ArnaudMoncondhuy\Synapse\Editing\SettingsFaults;
use ArnaudMoncondhuy\Synapse\Editing\SettingsSchema;
use ArnaudMoncondhuy\Synapse\Gateway\Ceilings;
use ArnaudMoncondhuy\Synapse\Gateway\Gateway;
use ArnaudMoncondhuy\Synapse\ModelRoute;
use ArnaudMoncondhuy\Synapse\Role;
use ArnaudMoncondhuy\Synapse\Settings;
use ArnaudMoncondhuy\Synapse\SettingsVersion;
use ArnaudMoncondhuy\Synapse\Stage;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryCallLog;
use ArnaudMoncondhuy\Synapse\Testing\InMemorySettingsStore;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\StagedTestPurpose;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\TestPurpose;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\TwiceStagedPurpose;
use ArnaudMoncondhuy\Synapse\Thinking;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\ModelCatalog\FallbackModelCatalog;
use Symfony\AI\Platform\ModelRouter\CatalogBasedModelRouter;
use Symfony\AI\Platform\Platform;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Provider;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\Test\MockModelClient;
use Symfony\AI\Platform\Test\MockResultConverter;
use Symfony\AI\Platform\TokenUsage\TokenUsage;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;

/**
 * Les étages d'une tâche : chacun prend son niveau et sa réflexion, d'après les réglages, sinon
 * d'après ce que l'application déclare.
 */
final class StagesTest extends TestCase
{
    private const array PRICE = [['since' => '2026-01-01', 'currency' => 'USD', 'input' => 1.0, 'output' => 10.0]];

    private const array ROLES = [
        'light' => ['model' => 'rapide', 'thinking' => 'minimal'],
        'standard' => ['model' => 'courant', 'thinking' => 'high'],
        'strong' => ['model' => 'puissant'],
    ];

    private MockClock $clock;

    private InMemoryCallLog $log;

    /** @var list<array{model: string, thinking: mixed}> les modèles appelés, dans l'ordre, avec la réflexion demandée */
    private array $asked = [];

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-12-20 10:00:00');
        $this->log = new InMemoryCallLog();
    }

    public function testEachStageTakesItsDeclaredLevelAndThinkingWhenTheSettingsSayNothing(): void
    {
        $settings = self::settings();

        self::assertSame(['rapide', Thinking::Minimal], self::of($settings->routeFor(StagedTestPurpose::Chat, 'quick')), 'au niveau de la tâche');
        self::assertSame(['courant', Thinking::High], self::of($settings->routeFor(StagedTestPurpose::Chat, 'tools')), 'à son niveau, avec la réflexion du niveau');
        self::assertSame(['rapide', Thinking::Low], self::of($settings->routeFor(StagedTestPurpose::Care, 'effort-1')), 'la réflexion déclarée passe avant celle du niveau');
        self::assertSame(['courant', Thinking::Low], self::of($settings->routeFor(StagedTestPurpose::Care, 'effort-2')));
        self::assertSame(['puissant', Thinking::Medium], self::of($settings->routeFor(StagedTestPurpose::Care, 'effort-3')));
        self::assertSame(Role::Strong, $settings->startingPresetOf(StagedTestPurpose::Care, 'effort-3'));
        self::assertSame(Role::Light, $settings->startingPresetOf(StagedTestPurpose::Care, 'effort-1'), 'un étage sans niveau prend celui de la tâche');
    }

    public function testTheSettingsChangeTheLevelTheModelOrTheThinkingOfAStage(): void
    {
        $settings = self::settings(['note_care' => ['thinking' => 'high', 'stages' => [
            'effort-1' => ['thinking' => 'medium'],
            'effort-2' => ['role' => 'strong'],
            'effort-3' => ['model' => 'autre', 'fallbacks' => ['puissant']],
        ]]]);

        self::assertSame(['rapide', Thinking::Medium], self::of($settings->routeFor(StagedTestPurpose::Care, 'effort-1')));
        self::assertSame(['puissant', Thinking::Low], self::of($settings->routeFor(StagedTestPurpose::Care, 'effort-2')), 'un autre niveau, la réflexion déclarée reste');
        self::assertSame(['autre', Thinking::Medium], self::of($settings->routeFor(StagedTestPurpose::Care, 'effort-3')));
        self::assertNull($settings->startingPresetOf(StagedTestPurpose::Care, 'effort-3'), 'un étage qui nomme son modèle n\'a pas de niveau');
        self::assertSame(['autre', 'puissant'], array_map(static fn (ModelRoute $route): string => $route->name, $settings->routesFor(StagedTestPurpose::Care, $this->clock->now(), stage: 'effort-3')), 'avec ses replis');
        self::assertSame(['rapide', Thinking::High], self::of($settings->routeFor(StagedTestPurpose::Care)), 'la tâche hors étage garde ses propres réglages');
        self::assertContains('autre', $settings->usedModels(), 'un modèle d\'étage sert encore');
    }

    public function testAStageAtTheLevelOfTheTaskFollowsTheModelTheTaskNamesAndItsPace(): void
    {
        $settings = self::settings(['chat' => ['model' => 'autre']], ['precise' => ['label' => 'Précise', 'role' => 'strong']]);

        self::assertSame('autre', $settings->routeFor(StagedTestPurpose::Chat, 'quick')?->name);
        self::assertSame('courant', $settings->routeFor(StagedTestPurpose::Chat, 'tools')?->name, 'un étage à son niveau ne suit pas le modèle de la tâche');
        self::assertSame(['puissant'], array_map(static fn (ModelRoute $route): string => $route->name, $settings->routesFor(StagedTestPurpose::Chat, $this->clock->now(), 'precise', stage: 'quick')), 'l\'allure du fil vaut pour l\'étage de la tâche');
        self::assertSame(['courant'], array_map(static fn (ModelRoute $route): string => $route->name, $settings->routesFor(StagedTestPurpose::Chat, $this->clock->now(), 'precise', stage: 'tools')));
    }

    public function testAnApplicationThatDeclaresNoStageIsServedAsBefore(): void
    {
        $gateway = $this->gateway();

        $gateway->ask(TestPurpose::Chat, 'Bonjour');
        $gateway->ask(StagedTestPurpose::Chat, 'Bonjour');

        self::assertSame(['courant', 'rapide'], array_column($this->asked, 'model'), 'un appel sans étage prend le modèle de la tâche');
        self::assertSame([null, null], array_map(static fn (CallRecord $record): ?string => $record->stage, $this->log->records()));
        self::assertSame([], Stage::of(TestPurpose::Chat));
    }

    public function testACallNamesItsStageAndTheJournalKeepsItWithItsLevel(): void
    {
        $gateway = $this->gateway();

        $gateway->ask(StagedTestPurpose::Care, 'Cette note traîne', context: new CallContext(account: 'anne', stage: 'effort-3'));
        $gateway->ask(StagedTestPurpose::Care, 'Cette note traîne', context: new CallContext(account: 'anne')->atStage('effort-2'));

        self::assertSame(['puissant', 'courant'], array_column($this->asked, 'model'));
        self::assertSame(['effort-3', 'effort-2'], array_map(static fn (CallRecord $record): ?string => $record->stage, $this->log->records()));
        self::assertSame([Role::Strong, Role::Standard], array_map(static fn (CallRecord $record): Role => $record->role, $this->log->records()));
    }

    public function testTheNeedsOfATaskHoldForEachOfItsStages(): void
    {
        $gateway = $this->gateway(['light' => ['model' => 'claude-haiku-4-5'], 'standard' => ['model' => 'gemini-3.5-flash-lite'], 'strong' => ['model' => 'claude-haiku-4-5']]);

        $gateway->ask(StagedTestPurpose::Wake, 'Écoute ce vocal', context: new CallContext(stage: 'triage'));

        self::assertSame(['gemini-3.5-flash-lite'], array_column($this->asked, 'model'), 'le modèle du tri n\'écoute pas l\'audio : un modèle des réglages qui l\'écoute répond');
    }

    public function testTheGatewayTellsTheModelOfAStageWithoutCallingIt(): void
    {
        $gateway = $this->gateway(['light' => ['model' => 'claude-haiku-4-5'], 'standard' => ['model' => 'gemini-3.5-flash-lite'], 'strong' => ['model' => 'claude-haiku-4-5']]);

        self::assertSame('gemini-3.5-flash-lite', $gateway->routeFor(StagedTestPurpose::Wake, new CallContext(stage: 'triage'))->name, 'remplacé comme à l\'appel');
        self::assertSame('claude-haiku-4-5', $gateway->routeFor(StagedTestPurpose::Care, new CallContext(stage: 'effort-3'))->name);
        self::assertSame(Thinking::Medium, $gateway->routeFor(StagedTestPurpose::Care, new CallContext(stage: 'effort-3'))->thinking);
        self::assertSame([], $this->asked);
        self::assertSame([], $this->log->records());
    }

    public function testAStageTheTaskDoesNotDeclareIsRefusedInTheCodeAndInTheSettings(): void
    {
        $gateway = $this->gateway();

        try {
            $gateway->ask(StagedTestPurpose::Chat, 'Bonjour', context: new CallContext(stage: 'inconnu'));
            self::fail('un étage non déclaré ne part pas');
        } catch (\InvalidArgumentException $refusal) {
            self::assertStringContainsString('« inconnu »', $refusal->getMessage());
        }

        self::assertSame([], $this->asked);

        $document = SettingsSchema::normalize(['roles' => ['light' => ['model' => 'rapide'], 'standard' => ['model' => 'rapide']], 'models' => ['rapide' => ['platform' => 'mock', 'family' => 'claude', 'region' => 'eu', 'prices' => self::PRICE]],
            'purposes' => ['chat' => ['stages' => ['inconnu' => ['thinking' => 'low'], 'tools' => ['model' => 'absent', 'fallbacks' => ['absent']]]]]]);
        $faults = implode("\n", SettingsFaults::of($document, StagedTestPurpose::class, ['mock']));

        self::assertStringContainsString('l\'étage « inconnu » de l\'usage « chat », qu\'il ne déclare pas', $faults);
        self::assertStringContainsString('L\'étage « tools » de l\'usage « chat » nomme le modèle « absent », qui n\'est pas déclaré', $faults);
        self::assertStringContainsString('L\'étage « tools » de l\'usage « chat » nomme deux fois le même modèle', $faults);
        self::assertStringContainsString('L\'étage « effort-3 » de l\'usage « note_care » demande le préréglage « strong », qu\'aucun modèle ne tient', $faults);
    }

    public function testATaskThatDeclaresTwoStagesOfTheSameNameStopsTheApplicationFromStarting(): void
    {
        self::assertSame([], SettingsFaults::ofPurposes(StagedTestPurpose::class));
        self::assertSame(['L\'usage '.TwiceStagedPurpose::class.'::Chat déclare deux étages « quick ».'], SettingsFaults::ofPurposes(TwiceStagedPurpose::class));

        $this->expectException(\InvalidArgumentException::class);
        new Stage('Avec Outils');
    }

    /**
     * @param array<string, mixed> $purposes
     * @param array<string, mixed> $paces
     */
    private static function settings(array $purposes = [], array $paces = []): Settings
    {
        $models = [];

        foreach (['rapide', 'courant', 'puissant', 'autre'] as $name) {
            $models[$name] = ['platform' => 'mock', 'family' => 'claude', 'region' => 'eu', 'prices' => self::PRICE];
        }

        return Settings::fromDocument(SettingsSchema::normalize(['roles' => self::ROLES, 'models' => $models, 'purposes' => $purposes, 'paces' => $paces]));
    }

    /**
     * @return array{0: ?string, 1: ?Thinking}
     */
    private static function of(?ModelRoute $route): array
    {
        return [$route?->name, $route?->thinking];
    }

    /**
     * @param array<string, array<string, mixed>> $roles
     */
    private function gateway(array $roles = self::ROLES): Gateway
    {
        $models = [];

        foreach ($roles as $role) {
            $models[$role['model']] = ['platform' => 'mock', 'family' => str_starts_with((string) $role['model'], 'gemini') ? 'gemini' : 'claude', 'region' => 'eu', 'prices' => self::PRICE];
        }

        $store = new InMemorySettingsStore();
        $store->add(new SettingsVersion('v1', $this->clock->now(), 'test', null, SettingsSchema::normalize(['roles' => $roles, 'models' => $models])));

        $client = new MockModelClient(function (Model $model, array|string $payload, array $options = []): ResultInterface {
            $this->asked[] = ['model' => $model->getName(), 'thinking' => $options['thinking'] ?? null];
            $result = new TextResult('réponse');
            $result->getMetadata()->add('token_usage', new TokenUsage(promptTokens: 100, completionTokens: 10));

            return $result;
        });
        $platform = new Platform([new Provider('mock', [$client], [new MockResultConverter()], new FallbackModelCatalog())], new CatalogBasedModelRouter());

        return new Gateway($store, new ServiceLocator(['mock' => static fn (): PlatformInterface => $platform]), new Ceilings($this->log, $this->clock), $this->log, $this->clock, new NullLogger());
    }
}
