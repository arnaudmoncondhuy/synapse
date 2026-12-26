<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit;

use ArnaudMoncondhuy\Synapse\Bridge\Google\VertexPlatforms;
use ArnaudMoncondhuy\Synapse\CallContext;
use ArnaudMoncondhuy\Synapse\CallRecord;
use ArnaudMoncondhuy\Synapse\CeilingReached;
use ArnaudMoncondhuy\Synapse\Currency;
use ArnaudMoncondhuy\Synapse\Editing\KnownModels;
use ArnaudMoncondhuy\Synapse\Editing\SettingsFaults;
use ArnaudMoncondhuy\Synapse\Editing\SettingsSchema;
use ArnaudMoncondhuy\Synapse\EmbeddingMismatch;
use ArnaudMoncondhuy\Synapse\EmbeddingTask;
use ArnaudMoncondhuy\Synapse\EmbeddingText;
use ArnaudMoncondhuy\Synapse\Gateway\Ceilings;
use ArnaudMoncondhuy\Synapse\Gateway\Gateway;
use ArnaudMoncondhuy\Synapse\ModelUnavailable;
use ArnaudMoncondhuy\Synapse\NoAbleModel;
use ArnaudMoncondhuy\Synapse\NoSettings;
use ArnaudMoncondhuy\Synapse\Outcome;
use ArnaudMoncondhuy\Synapse\ProviderFailure;
use ArnaudMoncondhuy\Synapse\Role;
use ArnaudMoncondhuy\Synapse\SettingsVersion;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryCallLog;
use ArnaudMoncondhuy\Synapse\Testing\InMemorySettingsStore;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\EmbeddingPurpose;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;

/**
 * Les empreintes passent par la porte, jusqu'au vrai pont de Vertex AI : seul le client HTTP est
 * simulé, et ce qu'il reçoit est ce qui partirait chez Google.
 */
final class EmbeddingsTest extends TestCase
{
    private MockClock $clock;

    private InMemoryCallLog $log;

    /** @var list<array{url: string, body: array<string, mixed>}> */
    private array $sent = [];

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-12-20 10:00:00');
        $this->log = new InMemoryCallLog();
    }

    public function testEmbeddingsGoThroughTheGatewayToVertexAndAreWrittenToTheJournalWithTheirCost(): void
    {
        $gateway = $this->gateway($this->google(tokens: 2_500_000));

        $result = $gateway->embed(EmbeddingPurpose::Memory, [new EmbeddingText('Le joint du hublot est fendu.', 'Lave-linge'), 'Sans titre'], context: new CallContext('compte-7', 'note:42'));

        self::assertSame('https://aiplatform.googleapis.com/v1/projects/projet-test/locations/global/publishers/google/models/gemini-embedding-2:batchEmbedContents', $this->sent[0]['url']);
        self::assertCount(2, $result->vectors);
        self::assertSame(3072, $result->dimensions());
        self::assertSame('gemini-embedding-2', $result->model);
        self::assertSame('empreintes', $result->name);
        self::assertSame(2_500_000, $result->tokens);
        self::assertSame(1, $result->calls);
        // 2,5 millions de tokens à 0,20 $ le million ; la sortie ne se paie pas.
        self::assertSame(500_000, $result->cost->micros);
        self::assertSame(Currency::Usd, $result->cost->currency);

        $record = $this->onlyRecord();
        self::assertSame('memory', $record->purpose);
        self::assertSame(Role::Embedding, $record->role);
        self::assertSame('gemini-embedding-2', $record->model);
        self::assertSame('global', $record->region);
        self::assertSame(Outcome::Answered, $record->outcome);
        self::assertSame(2_500_000, $record->inputTokens);
        self::assertSame(0, $record->outputTokens);
        self::assertSame(500_000, $record->costMicros);
        self::assertSame('compte-7', $record->account);
        self::assertSame('note:42', $record->subject);
    }

    public function testTheTaskPrefixesOfGeminiAreWrittenByTheProviderNotByTheApplication(): void
    {
        $gateway = $this->gateway($this->google());

        $gateway->embed(EmbeddingPurpose::Memory, [new EmbeddingText('Fuite au hublot', 'Lave-linge'), new EmbeddingText('Four froid', '  ')]);
        $gateway->embed(EmbeddingPurpose::Memory, ['où en est le lave-linge ?'], EmbeddingTask::Query);

        self::assertSame([
            ['content' => ['parts' => [['text' => 'title: Lave-linge | text: Fuite au hublot']]]],
            ['content' => ['parts' => [['text' => 'title: none | text: Four froid']]]],
        ], $this->sent[0]['body']['requests']);
        self::assertSame([['content' => ['parts' => [['text' => 'task: search result | query: où en est le lave-linge ?']]]]], $this->sent[1]['body']['requests']);

        $this->expectException(\InvalidArgumentException::class);
        $gateway->embed(EmbeddingPurpose::Memory, [new EmbeddingText('une recherche', 'avec un titre')], EmbeddingTask::Query);
    }

    public function testTheGatewaySplitsTheTextsBeyondWhatTheProviderAcceptsInOneCall(): void
    {
        $gateway = $this->gateway($this->google(tokens: 100));
        $texts = array_map(static fn (int $index): string => 'Morceau '.$index, range(1, 120));

        $result = $gateway->embed(EmbeddingPurpose::Memory, $texts);

        self::assertSame([50, 50, 20], array_map(static fn (array $call): int => \count($call['body']['requests']), $this->sent));
        self::assertCount(120, $result->vectors);
        self::assertSame(3, $result->calls);
        self::assertSame(300, $result->tokens);
        self::assertCount(3, $this->log->records());
        // L'ordre est gardé : la 51e empreinte est celle du 51e texte.
        self::assertSame((float) mb_strlen('title: none | text: Morceau 51'), $result->vectors[50][0]);
    }

    public function testTokensTheProviderDoesNotCountAreEstimatedAtOneForFourCharacters(): void
    {
        $gateway = $this->gateway($this->google(tokens: null));

        $result = $gateway->embed(EmbeddingPurpose::Memory, [str_repeat('a', 400)]);

        self::assertSame(101, $result->tokens);
        self::assertSame(101, $this->onlyRecord()->inputTokens);
    }

    public function testOnlyAnEmbeddingModelOfTheCatalogueComputesEmbeddingsAndAnotherDoesNotLeave(): void
    {
        $gateway = $this->gateway($this->google());

        $refusal = self::failureOf(static fn () => $gateway->embed(EmbeddingPurpose::Sorting, ['Bonjour']));

        self::assertInstanceOf(NoAbleModel::class, $refusal);
        self::assertStringContainsString('« niveau-rapide »', $refusal->getMessage());
        self::assertSame([], $this->sent);
        self::assertSame([], $this->log->records());

        // Une tâche d'un niveau de texte qui nomme un modèle d'empreintes en reçoit.
        $gateway->embed(EmbeddingPurpose::Search, ['Bonjour']);
        self::assertSame('search', $this->onlyRecord()->purpose);
    }

    public function testTheEmbeddingLevelAndATaskOfThatLevelNameOnlyEmbeddingModelsOfTheCatalogue(): void
    {
        $document = $this->document();
        $document['roles']['embedding'] = ['model' => 'niveau-rapide'];
        $document['purposes'] = ['memory' => ['model' => 'niveau-rapide']];

        $faults = SettingsFaults::of(SettingsSchema::normalize($document), EmbeddingPurpose::class, ['vertex']);

        self::assertContains('Pour le préréglage « empreintes », le modèle « niveau-rapide » n\'est pas un modèle d\'empreintes du catalogue : il ne rendrait pas d\'empreintes.', $faults);
        self::assertContains('Pour la tâche « memory », le modèle « niveau-rapide » n\'est pas un modèle d\'empreintes du catalogue : il ne rendrait pas d\'empreintes.', $faults);
        self::assertSame([], SettingsFaults::of(SettingsSchema::normalize($this->document()), EmbeddingPurpose::class, ['vertex']));
        self::assertSame(3072, KnownModels::find('gemini-embedding-2')?->dimensions);
    }

    public function testAnEmbeddingOfAnotherLengthThanTheApplicationExpectsIsRefusedAndStillBilled(): void
    {
        $gateway = $this->gateway($this->google(tokens: 1_000_000, length: 768));

        $refusal = self::failureOf(static fn () => $gateway->embed(EmbeddingPurpose::Memory, ['Bonjour'], dimensions: 3072));

        self::assertInstanceOf(EmbeddingMismatch::class, $refusal);
        self::assertSame('Le modèle « gemini-embedding-2 » a rendu une empreinte de 768 nombres, alors que l\'application en attend 3072.', $refusal->getMessage());
        $record = $this->onlyRecord();
        self::assertSame(Outcome::Unreadable, $record->outcome);
        self::assertSame(200_000, $record->costMicros);
    }

    public function testAShorterLengthIsAskedOfTheProviderAndALongerOneThanTheModelGivesNeverLeaves(): void
    {
        $gateway = $this->gateway($this->google(length: 768));

        $result = $gateway->embed(EmbeddingPurpose::Memory, ['Bonjour'], dimensions: 768);

        self::assertSame(768, $result->dimensions());
        self::assertSame(768, $this->sent[0]['body']['requests'][0]['outputDimensionality']);

        $this->sent = [];
        self::assertInstanceOf(\InvalidArgumentException::class, self::failureOf(static fn () => $gateway->embed(EmbeddingPurpose::Memory, ['Bonjour'], dimensions: 4096)));
        self::assertSame([], $this->sent);
    }

    public function testTheFullLengthOfTheModelIsNotAskedSinceItIsTheOneItGives(): void
    {
        $gateway = $this->gateway($this->google());

        $gateway->embed(EmbeddingPurpose::Memory, ['Bonjour'], dimensions: 3072);

        self::assertArrayNotHasKey('outputDimensionality', $this->sent[0]['body']['requests'][0]);
    }

    public function testAReachedCeilingStopsAnEmbeddingCallBeforeItLeavesAndTheRefusalIsWritten(): void
    {
        $gateway = $this->gateway($this->google(tokens: 10_000_000), daily: 1.0);

        $gateway->embed(EmbeddingPurpose::Memory, ['Bonjour']);
        $refusal = self::failureOf(static fn () => $gateway->embed(EmbeddingPurpose::Memory, ['Encore']));

        self::assertInstanceOf(CeilingReached::class, $refusal);
        self::assertCount(1, $this->sent);
        self::assertSame([Outcome::Answered, Outcome::Refused], array_map(static fn (CallRecord $record): Outcome => $record->outcome, $this->log->records()));
    }

    public function testAProviderThatCannotServeHandsTheCallToTheFallbackAndAllBatchesOfACallStayWithTheModelThatServed(): void
    {
        $gateway = $this->gateway($this->google(failing: ['eu' => 503]), fallback: true);
        $texts = array_map(static fn (int $index): string => 'Morceau '.$index, range(1, 60));

        $result = $gateway->embed(EmbeddingPurpose::Memory, $texts);

        self::assertSame('empreintes-secours', $result->name);
        self::assertSame(['eu', 'global', 'global'], array_map(static fn (array $call): string => str_contains($call['url'], '/locations/eu/') ? 'eu' : 'global', $this->sent));
        self::assertSame([Outcome::Failed, Outcome::Answered, Outcome::Answered], array_map(static fn (CallRecord $record): Outcome => $record->outcome, $this->log->records()));
        self::assertSame('unavailable', $this->log->records()[0]->error);
    }

    public function testACutEmbeddingCallIsCountedAtThePriceOfItsTextAndTheCeilingSeesItBeforeTheFallback(): void
    {
        $sent = 0;
        $gateway = $this->gateway(new MockHttpClient(static function () use (&$sent): never {
            ++$sent;

            throw new TransportException('Idle timeout reached for "https://aiplatform.googleapis.com/".');
        }), fallback: true, daily: 0.15);

        $failure = self::failureOf(static fn () => $gateway->embed(EmbeddingPurpose::Memory, [str_repeat('a', 4_000_000)]));

        self::assertInstanceOf(CeilingReached::class, $failure, 'le million de tokens envoyé compte 0,20 : le plafond de 0,15 est dépassé');
        self::assertSame(1, $sent);
        self::assertSame([Outcome::Interrupted, Outcome::Refused], array_map(static fn (CallRecord $record): Outcome => $record->outcome, $this->log->records()));
        self::assertSame(200_000, $this->log->records()[0]->referenceCostMicros);
    }

    public function testARefusedAccessSaysItsCauseAndTriesNoFallback(): void
    {
        $gateway = $this->gateway($this->google(failing: ['eu' => 403]), fallback: true);

        $failure = self::failureOf(static fn () => $gateway->embed(EmbeddingPurpose::Memory, ['Bonjour']));

        self::assertInstanceOf(ModelUnavailable::class, $failure);
        self::assertSame(ProviderFailure::Denied, $failure->attempts[0]['failure']);
        self::assertStringContainsString('le fournisseur refuse l\'accès', $failure->getMessage());
        self::assertCount(1, $this->sent);
        self::assertSame('denied', $this->onlyRecord()->error);
    }

    public function testATaskThatKeepsItsDataInEuropeNeverReachesAnEmbeddingModelServedElsewhere(): void
    {
        $gateway = $this->gateway($this->google(), zone: 'eu');

        self::assertInstanceOf(NoSettings::class, self::failureOf(static fn () => $gateway->embed(EmbeddingPurpose::Memory, ['Bonjour'])));
        self::assertSame([], $this->sent);
    }

    public function testTheDoctorTriesAnEmbeddingModelByAskingAnEmbedding(): void
    {
        $gateway = $this->gateway($this->google());

        self::assertNull($gateway->probe('empreintes'));
        self::assertSame([['content' => ['parts' => [['text' => 'task: search result | query: ok']]]]], $this->sent[0]['body']['requests']);
        self::assertSame('synapse:doctor', $this->onlyRecord()->purpose);
    }

    /**
     * Google, tel que le client HTTP le voit : une empreinte par texte, dont le premier nombre est la
     * longueur du texte reçu.
     *
     * @param array<string, int> $failing le code HTTP rendu dans une région
     */
    private function google(?int $tokens = 10, int $length = 3072, array $failing = []): MockHttpClient
    {
        return new MockHttpClient(function (string $method, string $url, array $options) use ($tokens, $length, $failing): JsonMockResponse {
            $body = json_decode((string) ($options['body'] ?? '{}'), true);
            \assert(\is_array($body));
            $this->sent[] = ['url' => $url, 'body' => $body];

            foreach ($failing as $region => $status) {
                if (str_contains($url, '/locations/'.$region.'/')) {
                    return new JsonMockResponse(['error' => ['message' => 'Le secret du fournisseur.']], ['http_code' => $status]);
                }
            }

            $embeddings = array_map(static fn (array $request): array => ['values' => [(float) mb_strlen($request['content']['parts'][0]['text']), ...array_fill(0, $length - 1, 0.5)]], $body['requests']);

            return new JsonMockResponse(['embeddings' => $embeddings] + (null === $tokens ? [] : ['usageMetadata' => ['promptTokenCount' => $tokens]]));
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function document(string $zone = 'any', bool $fallback = false, ?float $daily = null): array
    {
        $price = [['since' => '2026-01-01', 'currency' => 'USD', 'input' => 0.20, 'output' => 0.0]];

        return [
            'currency' => 'USD',
            'zones' => ['default' => $zone],
            'roles' => [
                'light' => ['model' => 'niveau-rapide'],
                'embedding' => ['model' => $fallback ? 'empreintes-eu' : 'empreintes', 'fallbacks' => $fallback ? ['empreintes-secours'] : []],
            ],
            'models' => [
                'niveau-rapide' => ['model' => 'gemini-test', 'platform' => 'vertex', 'family' => 'gemini', 'region' => 'global', 'prices' => [['since' => '2026-01-01', 'currency' => 'USD', 'input' => 1.0, 'output' => 1.0]]],
                'empreintes' => ['model' => 'gemini-embedding-2', 'platform' => 'vertex', 'family' => 'gemini', 'region' => 'global', 'prices' => $price],
                'empreintes-eu' => ['model' => 'gemini-embedding-2', 'platform' => 'vertex', 'family' => 'gemini', 'region' => 'eu', 'prices' => $price],
                'empreintes-secours' => ['model' => 'gemini-embedding-2', 'platform' => 'vertex', 'family' => 'gemini', 'region' => 'global', 'prices' => $price],
            ],
            'purposes' => ['search' => ['model' => 'empreintes']],
            'ceilings' => ['daily' => $daily, 'purposes' => []],
        ];
    }

    private function gateway(MockHttpClient $http, string $zone = 'any', bool $fallback = false, ?float $daily = null): Gateway
    {
        $store = new InMemorySettingsStore();
        $store->add(new SettingsVersion('v1', $this->clock->now(), 'test', null, SettingsSchema::normalize($this->document($zone, $fallback, $daily))));

        return new Gateway(
            $store,
            new ServiceLocator(['vertex' => static fn (): VertexPlatforms => new VertexPlatforms('projet-test', $http)]),
            new Ceilings($this->log, $this->clock),
            $this->log,
            $this->clock,
            new NullLogger(),
        );
    }

    private function onlyRecord(): CallRecord
    {
        $records = $this->log->records();
        self::assertCount(1, $records);

        return $records[0];
    }

    private static function failureOf(\Closure $call): ?\Throwable
    {
        try {
            $call();
        } catch (\Throwable $failure) {
            return $failure;
        }

        return null;
    }
}
