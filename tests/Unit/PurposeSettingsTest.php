<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit;

use ArnaudMoncondhuy\Synapse\Agent\GatewayPlatform;
use ArnaudMoncondhuy\Synapse\CallContext;
use ArnaudMoncondhuy\Synapse\CallRecord;
use ArnaudMoncondhuy\Synapse\Editing\SettingsFaults;
use ArnaudMoncondhuy\Synapse\Editing\SettingsSchema;
use ArnaudMoncondhuy\Synapse\Family;
use ArnaudMoncondhuy\Synapse\Gateway\Ceilings;
use ArnaudMoncondhuy\Synapse\Gateway\FamilyDialect;
use ArnaudMoncondhuy\Synapse\Gateway\Gateway;
use ArnaudMoncondhuy\Synapse\Money;
use ArnaudMoncondhuy\Synapse\Settings;
use ArnaudMoncondhuy\Synapse\SettingsVersion;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryCallLog;
use ArnaudMoncondhuy\Synapse\Testing\InMemorySettingsStore;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\StagedTestPurpose;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\TestPurpose;
use ArnaudMoncondhuy\Synapse\Thinking;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\ModelCatalog\FallbackModelCatalog;
use Symfony\AI\Platform\ModelRouter\CatalogBasedModelRouter;
use Symfony\AI\Platform\Platform;
use Symfony\AI\Platform\PlatformOptions;
use Symfony\AI\Platform\Provider;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\Result\Stream\Delta\TextDelta;
use Symfony\AI\Platform\Result\StreamResult;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\Test\MockModelClient;
use Symfony\AI\Platform\Test\MockResultConverter;
use Symfony\AI\Platform\TokenUsage\TokenUsage;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;

/**
 * Ce qu'un usage règle autrement que son rôle, la porte vue par une boucle d'agent de
 * l'application, et la famille compatible OpenAI.
 */
final class PurposeSettingsTest extends TestCase
{
    /** @var list<array{model: string, options: array<string, mixed>}> */
    private array $asked = [];

    public function testAPurposeMayNameItsOwnModelInsteadOfTheModelOfItsRole(): void
    {
        $settings = self::settings(['chat' => ['model' => 'other', 'fallbacks' => ['claude']]]);
        $day = new \DateTimeImmutable('2026-12-17');

        self::assertSame(['other', 'claude'], array_map(static fn ($route): string => $route->name, $settings->routesFor(TestPurpose::Chat, $day)));
        self::assertSame(['main'], array_map(static fn ($route): string => $route->name, $settings->routesFor(TestPurpose::Sorting, $day)));
        self::assertContains('other', $settings->usedModels());
    }

    public function testAPurposeMayKeepTheModelsOfItsRoleWithItsOwnThinking(): void
    {
        $settings = self::settings(['chat' => ['thinking' => 'high']]);

        $chat = $settings->routeFor(TestPurpose::Chat);
        $sorting = $settings->routeFor(TestPurpose::Sorting);

        self::assertNotNull($chat);
        self::assertNotNull($sorting);
        self::assertSame('main', $chat->name);
        self::assertSame(Thinking::High, $chat->thinking);
        self::assertSame(Thinking::Low, $sorting->thinking);
    }

    public function testAPurposeMayAllowItselfOtherRoundsAndAnotherCeilingPerAnswer(): void
    {
        $settings = self::settings(['sorting' => ['rounds' => 1], 'research' => ['rounds' => 20, 'answer' => 0.2]]);

        self::assertSame(1, $settings->roundsFor(TestPurpose::Sorting));
        self::assertSame(20, $settings->roundsFor(TestPurpose::Research));
        self::assertSame(10, $settings->roundsFor(TestPurpose::Chat));
        self::assertEquals(Money::of(0.2, $settings->exchange->reference), $settings->answerCeilingFor(TestPurpose::Research));
        self::assertEquals(Money::of(0.1, $settings->exchange->reference), $settings->answerCeilingFor(TestPurpose::Chat));
    }

    public function testSettingsAboutAPurposeMustNameADeclaredPurposeAndDeclaredModels(): void
    {
        $faults = SettingsFaults::of(self::document([
            'inconnu' => ['rounds' => 2],
            'chat' => ['model' => 'absent'],
            'sorting' => ['fallbacks' => ['main']],
        ]), TestPurpose::class, ['test.platform']);

        self::assertContains('Des réglages visent l\'usage « inconnu », que l\'application ne déclare pas.', $faults);
        self::assertContains('L\'usage « chat » nomme le modèle « absent », qui n\'est pas déclaré.', $faults);
        self::assertContains('L\'usage « sorting » nomme des replis sans nommer son modèle.', $faults);
    }

    public function testAModelOfTheOpenAiFamilyIsNeverAskedForAThinkingLevel(): void
    {
        $this->gateway(new InMemoryCallLog(), ['chat' => ['model' => 'open', 'thinking' => 'high']])->ask(TestPurpose::Chat, new MessageBag(Message::ofUser('Bonjour')));

        self::assertSame('openai/gpt-oss-120b-maas', $this->asked[0]['model']);
        self::assertSame(['stream' => false], $this->asked[0]['options']);
    }

    /**
     * @param array<string, array<string, mixed>> $purposes
     */
    #[TestWith([['chat' => ['model' => 'open', 'thinking' => 'high']], 'La tâche « chat » demande un effort de réflexion que le modèle « open » ne sait pas régler : il répond sans ce réglage.'])]
    #[TestWith([['chat' => ['model' => 'main', 'fallbacks' => ['claude', 'open'], 'thinking' => 'low']], 'La tâche « chat » demande un effort de réflexion que le modèle « open » ne sait pas régler : il répond sans ce réglage.'])]
    #[TestWith([['sorting' => ['model' => 'main', 'fallbacks' => ['open', 'other-open'], 'thinking' => 'low']], 'La tâche « sorting » demande un effort de réflexion que les modèles « open » et « other-open » ne savent pas régler : ils répondent sans ce réglage.'])]
    public function testAThinkingThatAModelCannotSetIsSaidWithoutPreventingTheSave(array $purposes, string $warning): void
    {
        $document = self::document($purposes);

        self::assertSame([], SettingsFaults::of($document, TestPurpose::class, ['test.platform']));
        self::assertSame([$warning], SettingsFaults::thinkingWarnings($document, TestPurpose::class));
    }

    public function testAThinkingSetOnAPresetOrAStageOrOverAPresetIsSaidToo(): void
    {
        $document = self::document(['note_care' => ['stages' => ['effort-2' => ['model' => 'open', 'thinking' => 'low']]], 'chat' => ['thinking' => 'high'], 'wake' => ['thinking' => 'high']]);
        $document['roles']['strong'] = ['model' => 'main', 'fallbacks' => ['open'], 'thinking' => 'low'];
        $document['roles']['light'] = ['model' => 'open', 'fallbacks' => [], 'thinking' => null];

        self::assertSame([
            'Le préréglage « strong » demande un effort de réflexion que le modèle « open » ne sait pas régler : il répond sans ce réglage.',
            'La tâche « chat » demande un effort de réflexion que le modèle « open » ne sait pas régler : il répond sans ce réglage.',
            'L\'étage « effort-2 » de la tâche « note_care » demande un effort de réflexion que le modèle « open » ne sait pas régler : il répond sans ce réglage.',
        ], SettingsFaults::thinkingWarnings($document, StagedTestPurpose::class));
    }

    public function testTheUsageOfAnOpenAiCompatibleModelCountsTheCacheInItsInputAndTheThinkingInItsOutput(): void
    {
        $usage = FamilyDialect::usage(Family::OpenAi, new TokenUsage(promptTokens: 1000, completionTokens: 300, thinkingTokens: 100, cachedTokens: 400));

        self::assertSame(600, $usage->input);
        self::assertSame(400, $usage->cacheRead);
        self::assertSame(200, $usage->output);
        self::assertSame(100, $usage->thinking);
    }

    public function testAnAgentLoopOfTheApplicationGoesThroughTheGatewayWithTheModelOfThePurpose(): void
    {
        $log = new InMemoryCallLog();
        $platform = new GatewayPlatform($this->gateway($log, ['chat' => ['model' => 'other']]));

        $result = $platform->invoke('nom-ignoré', new MessageBag(Message::ofUser('Bonjour')), [
            GatewayPlatform::PURPOSE => TestPurpose::Chat,
            GatewayPlatform::CONTEXT => new CallContext(account: 'compte-7'),
        ])->getResult();

        self::assertSame('réponse de other-chez-le-fournisseur', $result->getContent());
        self::assertSame('other-chez-le-fournisseur', $this->asked[0]['model']);
        self::assertArrayNotHasKey(GatewayPlatform::PURPOSE, $this->asked[0]['options']);
        self::assertSame(['chat'], array_map(static fn (CallRecord $record): string => $record->purpose, $log->records()));
        self::assertSame('compte-7', $log->records()[0]->account);
    }

    public function testAnAgentLoopThatAsksForAStreamReceivesOne(): void
    {
        $platform = new GatewayPlatform($this->gateway(new InMemoryCallLog()));

        $result = $platform->invoke('nom-ignoré', new MessageBag(Message::ofUser('Bonjour')), [GatewayPlatform::PURPOSE => TestPurpose::Chat, 'stream' => true])->getResult();

        self::assertInstanceOf(StreamResult::class, $result);
        self::assertSame('réponse de main', implode('', array_map(static fn (TextDelta $delta): string => $delta->getText(), array_filter(iterator_to_array($result->getContent(), false), static fn (mixed $part): bool => $part instanceof TextDelta))));
    }

    public function testACallThroughTheGatewayPlatformMustNameItsPurpose(): void
    {
        try {
            new GatewayPlatform($this->gateway(new InMemoryCallLog()))->invoke('modèle', 'Bonjour');
            self::fail('L\'appel ne doit pas partir.');
        } catch (\LogicException $refusal) {
            self::assertSame('Un appel par la porte nomme son usage dans l\'option « synapse_purpose ».', $refusal->getMessage());
        }
    }

    public function testClaudeMayWriteALongAnswerUnlessTheCallSetsItsOwnLimit(): void
    {
        $gateway = $this->gateway(new InMemoryCallLog(), ['chat' => ['model' => 'claude']]);

        $gateway->ask(TestPurpose::Chat, 'Bonjour');
        $gateway->ask(TestPurpose::Chat, 'Bonjour', [PlatformOptions::MAX_OUTPUT_TOKENS => 500]);

        self::assertSame(FamilyDialect::CLAUDE_LONGEST_ANSWER, $this->asked[0]['options'][PlatformOptions::MAX_OUTPUT_TOKENS]);
        self::assertSame(500, $this->asked[1]['options'][PlatformOptions::MAX_OUTPUT_TOKENS]);
    }

    /**
     * @param array<string, array<string, mixed>> $purposes
     */
    private function gateway(InMemoryCallLog $log, array $purposes = []): Gateway
    {
        $clock = new MockClock('2026-12-17 10:00:00');
        $store = new InMemorySettingsStore();
        $store->add(new SettingsVersion('v1', $clock->now(), 'test', null, self::document($purposes)));
        $client = new MockModelClient(function (Model $model, mixed $payload, array $options): ResultInterface {
            $name = $model->getName();
            $this->asked[] = ['model' => $name, 'options' => $options];
            $usage = new TokenUsage(promptTokens: 1000, completionTokens: 10);

            if (true === ($options['stream'] ?? false)) {
                return new StreamResult((static function () use ($name, $usage): \Generator {
                    yield new TextDelta('réponse de '.$name);
                    yield $usage;
                })());
            }

            $result = new TextResult('réponse de '.$name);
            $result->getMetadata()->add('token_usage', $usage);

            return $result;
        });
        $platform = new Platform([new Provider('mock', [$client], [new MockResultConverter()], new FallbackModelCatalog())], new CatalogBasedModelRouter());

        return new Gateway($store, new ServiceLocator(['test.platform' => static fn (): Platform => $platform]), new Ceilings($log, $clock), $log, $clock);
    }

    /**
     * @param array<string, array<string, mixed>> $purposes
     */
    private static function settings(array $purposes): Settings
    {
        return Settings::fromDocument(self::document($purposes));
    }

    /**
     * @param array<string, array<string, mixed>> $purposes
     *
     * @return array<string, mixed>
     */
    private static function document(array $purposes): array
    {
        $price = [['since' => '2026-01-01', 'currency' => 'USD', 'input' => 1.0, 'output' => 10.0]];

        return SettingsSchema::normalize([
            'zones' => ['default' => 'any'],
            'roles' => [
                'light' => ['model' => 'main', 'thinking' => 'low'],
                'standard' => ['model' => 'main'],
                'strong' => ['model' => 'main'],
            ],
            'models' => [
                'main' => ['platform' => 'test.platform', 'family' => 'gemini', 'region' => 'global', 'prices' => $price],
                'other' => ['model' => 'other-chez-le-fournisseur', 'platform' => 'test.platform', 'family' => 'gemini', 'region' => 'global', 'prices' => $price],
                'claude' => ['platform' => 'test.platform', 'family' => 'claude', 'region' => 'global', 'prices' => $price],
                'open' => ['model' => 'openai/gpt-oss-120b-maas', 'platform' => 'test.platform', 'family' => 'openai', 'region' => 'global', 'prices' => $price],
                'other-open' => ['platform' => 'test.platform', 'family' => 'openai', 'region' => 'global', 'prices' => $price],
            ],
            'ceilings' => ['answer' => 0.1],
            'purposes' => $purposes,
        ]);
    }
}
