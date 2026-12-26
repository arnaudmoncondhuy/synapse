<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit;

use ArnaudMoncondhuy\Synapse\Bridge\Anthropic\ClaudeCatalog;
use ArnaudMoncondhuy\Synapse\Bridge\Google\VertexPlatforms;
use ArnaudMoncondhuy\Synapse\CallContext;
use ArnaudMoncondhuy\Synapse\Capability;
use ArnaudMoncondhuy\Synapse\Editing\SettingsSchema;
use ArnaudMoncondhuy\Synapse\Gateway\Ceilings;
use ArnaudMoncondhuy\Synapse\Gateway\Gateway;
use ArnaudMoncondhuy\Synapse\SettingsVersion;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryCallLog;
use ArnaudMoncondhuy\Synapse\Testing\InMemorySettingsStore;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\TestPurpose;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Bridge\Anthropic\Factory as AnthropicFactory;
use Symfony\AI\Platform\Bridge\Generic\Factory as OpenFactory;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;

/**
 * Les options qu'un appel écrit une fois, sous un nom commun, et ce que chaque fournisseur en
 * reçoit : seul le client HTTP est simulé.
 */
final class CommonOptionsTest extends TestCase
{
    /** @var list<array<string, mixed>> le corps de chaque demande partie, dans l'ordre */
    private array $sent = [];

    public function testATemperatureIsWrittenOnceAndSaidInTheWordsOfEachModelFallbacksIncluded(): void
    {
        $this->ask([Gateway::TEMPERATURE => 0.2], busy: 2);

        self::assertCount(3, $this->sent);
        self::assertSame(0.2, $this->sent[0]['generation_config']['temperature'] ?? null);
        self::assertSame(0.2, $this->sent[1]['temperature'] ?? null);
        self::assertSame(0.2, $this->sent[2]['temperature'] ?? null);
        self::assertStringNotContainsString('synapse_', (string) json_encode($this->sent));
    }

    /**
     * @param array<string, mixed> $options
     */
    #[DataProvider('temperatures')]
    public function testATemperatureAModelRefusesIsLeftOutInsteadOfFailingTheCall(string $model, string $family, ?string $thinking, array $options, int|float|null $expected): void
    {
        $this->ask($options, $model, $family, $thinking);

        self::assertEquals($expected, $this->sent[0]['temperature'] ?? $this->sent[0]['generation_config']['temperature'] ?? null);
        self::assertStringNotContainsString('synapse_', (string) json_encode($this->sent));
    }

    /**
     * @return iterable<string, array{string, string, ?string, array<string, mixed>, int|float|null}>
     */
    public static function temperatures(): iterable
    {
        $cold = [Gateway::TEMPERATURE => 0.0];

        yield 'Claude d\'avant 4.7, sans réflexion' => ['claude-haiku-4-5', 'claude', null, $cold, 0.0];
        yield 'Claude d\'avant 4.7, réflexion éteinte' => ['claude-sonnet-4-6', 'claude', 'minimal', $cold, 0.0];
        yield 'Claude d\'avant 4.7, qui réfléchit dans un budget' => ['claude-haiku-4-5', 'claude', 'low', $cold, null];
        yield 'Claude d\'avant 4.7, qui réfléchit à son idée' => ['claude-opus-4-6', 'claude', 'high', $cold, null];
        yield 'Claude depuis 4.7' => ['claude-opus-5-6', 'claude', null, $cold, null];
        yield 'Claude absent du catalogue' => ['claude-inconnu', 'claude', null, $cold, null];
        yield 'Claude ne monte pas au-delà de 1' => ['claude-haiku-4-5', 'claude', null, [Gateway::TEMPERATURE => 1.4], 1];
        yield 'Claude ne prend pas les deux à la fois' => ['claude-haiku-4-5', 'claude', null, $cold + ['top_p' => 0.9], null];
        yield 'Gemini' => ['gemini-3.5-flash', 'gemini', 'low', [Gateway::TEMPERATURE => 1.4], 1.4];
        yield 'Gemini qui dessine et la refuse' => ['gemini-nano-banana-3', 'gemini', null, $cold, null];
        yield 'Gemini qui dessine et la prend' => ['gemini-3-pro-image', 'gemini', null, $cold, 0.0];
        yield 'modèle ouvert' => ['gpt-oss-120b', 'openai', null, [Gateway::TEMPERATURE => 1.4], 1.4];
        yield 'nulle' => ['gpt-oss-120b', 'openai', null, [Gateway::TEMPERATURE => null], null];
    }

    /**
     * @param array<string, mixed>  $options
     * @param ?array<string, mixed> $expected
     */
    #[DataProvider('images')]
    public function testTheShapeAndTheSizeOfAnImageAreSaidUnderCommonNamesAndWhatAModelDoesNotServeIsLeftOut(string $model, array $options, ?array $expected): void
    {
        $this->ask($options, $model, 'gemini', capabilities: [Capability::ImageOutput]);

        self::assertSame($expected, $this->sent[0]['generation_config']['imageConfig'] ?? null);
        self::assertSame(['TEXT', 'IMAGE'], $this->sent[0]['generation_config']['responseModalities'] ?? null);
        self::assertStringNotContainsString('synapse_', (string) json_encode($this->sent));
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, ?array<string, mixed>}>
     */
    public static function images(): iterable
    {
        $wide = [Gateway::IMAGE_RATIO => '16:9', Gateway::IMAGE_SIZE => '2K'];

        yield 'les deux' => ['gemini-3-pro-image', $wide, ['aspectRatio' => '16:9', 'imageSize' => '2K']];
        yield 'les proportions seules' => ['gemini-3-pro-image', [Gateway::IMAGE_RATIO => '1:1'], ['aspectRatio' => '1:1']];
        yield 'un modèle qui ne sert qu\'une taille' => ['gemini-3.1-flash-lite-image', $wide, ['aspectRatio' => '16:9']];
        yield 'une taille d\'un seul modèle, chez lui' => ['gemini-nano-banana-3', [Gateway::IMAGE_SIZE => '8K'], ['imageSize' => '8K']];
        yield 'une taille d\'un seul modèle, ailleurs' => ['gemini-3-pro-image', [Gateway::IMAGE_SIZE => '8K'], null];
        yield 'des proportions que ce modèle ne sert pas' => ['gemini-3-pro-image', [Gateway::IMAGE_RATIO => '1:8', Gateway::IMAGE_SIZE => '2K'], ['imageSize' => '2K']];
        yield 'des proportions que le petit modèle ne sert pas' => ['gemini-3.1-flash-lite-image', [Gateway::IMAGE_RATIO => '4:1'], null];
        yield 'les mêmes, chez un modèle qui les sert' => ['gemini-3.1-flash-image', [Gateway::IMAGE_RATIO => '1:8'], ['aspectRatio' => '1:8']];
        yield 'un modèle absent du catalogue' => ['gemini-9-image', $wide, ['aspectRatio' => '16:9', 'imageSize' => '2K']];
    }

    public function testTheOptionsOfAnImageNeverReachACallThatDrawsNothing(): void
    {
        $options = [Gateway::IMAGE_RATIO => '16:9', Gateway::IMAGE_SIZE => '2K'];
        $this->ask($options, 'gemini-3.5-flash', 'gemini');
        $this->ask($options, 'claude-haiku-4-5', 'claude');
        $this->ask($options, 'gpt-oss-120b', 'openai');

        self::assertCount(3, $this->sent);
        self::assertStringNotContainsString('16:9', (string) json_encode($this->sent));
        self::assertStringNotContainsString('synapse_', (string) json_encode($this->sent));
    }

    public function testAnOptionWrittenTheWayOfAProviderLeavesAsBeforeAndWinsOverTheCommonName(): void
    {
        $this->ask(['generationConfig' => ['temperature' => 0.8, 'imageConfig' => ['aspectRatio' => '4:3']]], 'gemini-3-pro-image', 'gemini', capabilities: [Capability::ImageOutput]);
        $this->ask(['generationConfig' => ['temperature' => 0.8, 'imageConfig' => ['aspectRatio' => '4:3']], Gateway::TEMPERATURE => 0.1, Gateway::IMAGE_RATIO => '1:1', Gateway::IMAGE_SIZE => '1K'], 'gemini-3-pro-image', 'gemini', capabilities: [Capability::ImageOutput]);
        $this->ask(['temperature' => 0.7], 'claude-opus-5-6', 'claude');
        $this->ask(['temperature' => 0.7, Gateway::TEMPERATURE => 0.1], 'gpt-oss-120b', 'openai');

        self::assertSame([0.8, ['aspectRatio' => '4:3']], [$this->sent[0]['generation_config']['temperature'], $this->sent[0]['generation_config']['imageConfig']]);
        self::assertSame(0.8, $this->sent[1]['generation_config']['temperature']);
        self::assertEquals(['aspectRatio' => '4:3', 'imageSize' => '1K'], $this->sent[1]['generation_config']['imageConfig']);
        self::assertSame(0.7, $this->sent[2]['temperature']);
        self::assertSame(0.7, $this->sent[3]['temperature']);
    }

    #[DataProvider('mistakes')]
    public function testACommonOptionWrittenWrongIsRefusedBeforeLeavingAndSaysWhatItTakes(string $option, mixed $value, string $said): void
    {
        try {
            $this->ask([$option => $value], 'gemini-3-pro-image', 'gemini', capabilities: [Capability::ImageOutput]);
            self::fail('Une option mal écrite ne part pas.');
        } catch (\InvalidArgumentException $refused) {
            self::assertStringContainsString($said, $refused->getMessage());
        }

        self::assertSame([], $this->sent);
    }

    /**
     * @return iterable<string, array{string, mixed, string}>
     */
    public static function mistakes(): iterable
    {
        yield 'une température en mots' => [Gateway::TEMPERATURE, 'froide', 'un nombre de 0 à 2'];
        yield 'une température trop haute' => [Gateway::TEMPERATURE, 2.1, 'un nombre de 0 à 2'];
        yield 'des proportions inconnues' => [Gateway::IMAGE_RATIO, '16/9', '16:9'];
        yield 'une taille en minuscules' => [Gateway::IMAGE_SIZE, '2k', '2K'];
    }

    public function testAnImposedSchemaIsWrittenOnceAndSaidInTheWordsOfEachFamily(): void
    {
        $schema = ['type' => 'object', 'properties' => ['panne' => ['type' => 'string']], 'required' => ['panne'], 'additionalProperties' => false];
        $this->ask(['response_format' => ['type' => 'json_schema', 'json_schema' => ['name' => 'repair', 'strict' => true, 'schema' => $schema]]], busy: 2);

        self::assertSame('application/json', $this->sent[0]['generation_config']['responseMimeType'] ?? null);
        self::assertSame(['type' => 'string'], $this->sent[0]['generation_config']['responseSchema']['properties']['panne'] ?? null);
        self::assertArrayNotHasKey('response_format', $this->sent[0]);
        self::assertSame('json_schema', $this->sent[1]['output_config']['format']['type'] ?? null);
        self::assertArrayNotHasKey('response_format', $this->sent[1]);
        self::assertSame($schema, $this->sent[2]['response_format']['json_schema']['schema'] ?? null);
    }

    /**
     * @param array<string, mixed> $options
     * @param list<Capability>     $capabilities
     * @param int                  $busy         combien de demandes le fournisseur refuse d'abord, faute de quota
     */
    private function ask(array $options, ?string $model = null, string $family = 'gemini', ?string $thinking = null, array $capabilities = [], int $busy = 0): void
    {
        $http = new MockHttpClient(function (string $method, string $url, array $request) use ($busy): JsonMockResponse {
            $body = json_decode((string) $request['body'], true);
            self::assertIsArray($body);
            $this->sent[] = $body;

            if (\count($this->sent) <= $busy) {
                return new JsonMockResponse(['error' => ['message' => 'quota']], ['http_code' => 429]);
            }

            return new JsonMockResponse(match (true) {
                str_contains($url, 'googleapis') => ['candidates' => [['content' => ['parts' => [['text' => '{}']]], 'finishReason' => 'STOP']]],
                str_contains($url, 'anthropic') => ['content' => [['type' => 'text', 'text' => '{}']], 'stop_reason' => 'end_turn', 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]],
                default => ['choices' => [['message' => ['role' => 'assistant', 'content' => '{}'], 'finish_reason' => 'stop']]],
            });
        });
        $platforms = ['gemini' => 'vertex', 'claude' => 'anthropic', 'openai' => 'open'];
        $price = [['since' => '2026-01-01', 'currency' => 'USD', 'input' => 1.0, 'output' => 1.0]];
        $clock = new MockClock('2026-12-26 10:00:00');
        $log = new InMemoryCallLog();
        $store = new InMemorySettingsStore();
        $store->add(new SettingsVersion('v1', $clock->now(), 'test', null, SettingsSchema::normalize([
            'currency' => 'USD',
            'zones' => ['default' => 'any'],
            'roles' => array_fill_keys(['light', 'standard', 'strong'], ['model' => 'gemini', 'fallbacks' => ['claude', 'open']]),
            'models' => [
                'gemini' => ['model' => 'gemini-3.5-flash', 'platform' => 'vertex', 'family' => 'gemini', 'region' => 'eu', 'prices' => $price],
                'claude' => ['model' => 'claude-haiku-4-5', 'platform' => 'anthropic', 'family' => 'claude', 'prices' => $price],
                'open' => ['model' => 'gpt-oss-120b', 'platform' => 'open', 'family' => 'openai', 'prices' => $price],
                'chosen' => ['model' => $model ?? 'gemini-3.5-flash', 'platform' => $platforms[$family], 'family' => $family, 'region' => 'eu', 'prices' => $price],
            ],
            'purposes' => null === $model ? [] : [TestPurpose::Chat->value => ['model' => 'chosen', 'fallbacks' => []] + (null === $thinking ? [] : ['thinking' => $thinking])],
        ])));

        new Gateway(
            $store,
            new ServiceLocator([
                'anthropic' => static fn (): PlatformInterface => AnthropicFactory::createPlatform('clé-test', $http, new ClaudeCatalog()),
                'vertex' => static fn (): VertexPlatforms => new VertexPlatforms('projet-test', $http),
                'open' => static fn (): PlatformInterface => OpenFactory::createPlatform('https://open.test', 'cle-test', $http),
            ]),
            new Ceilings($log, $clock),
            $log,
            $clock,
        )->ask(TestPurpose::Chat, new MessageBag(Message::ofUser('Bonjour')), $options, new CallContext(), $capabilities);
    }
}
