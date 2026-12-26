<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit;

use ArnaudMoncondhuy\Synapse\Bridge\Web\AdminScreen;
use ArnaudMoncondhuy\Synapse\CallContext;
use ArnaudMoncondhuy\Synapse\CallRecord;
use ArnaudMoncondhuy\Synapse\CeilingReached;
use ArnaudMoncondhuy\Synapse\Conversation\Chat;
use ArnaudMoncondhuy\Synapse\Editing\SettingsFaults;
use ArnaudMoncondhuy\Synapse\Editing\SettingsSchema;
use ArnaudMoncondhuy\Synapse\Gateway\CallSlots;
use ArnaudMoncondhuy\Synapse\Gateway\Ceilings;
use ArnaudMoncondhuy\Synapse\Gateway\Gateway;
use ArnaudMoncondhuy\Synapse\Gateway\HourlyCalls;
use ArnaudMoncondhuy\Synapse\ModelUnavailable;
use ArnaudMoncondhuy\Synapse\Outcome;
use ArnaudMoncondhuy\Synapse\QuotaRetry;
use ArnaudMoncondhuy\Synapse\Settings;
use ArnaudMoncondhuy\Synapse\SettingsVersion;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryCallLog;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryModelRests;
use ArnaudMoncondhuy\Synapse\Testing\InMemorySettingsStore;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\BusyClock;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\TestPurpose;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Bridge\Generic\Factory;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Result\Stream\Delta\TextDelta;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Le nouvel essai du même modèle quand le quota de son fournisseur est atteint
 * (`purposes.<usage>.quota_retry`).
 */
final class QuotaRetryTest extends TestCase
{
    private const string START = '2026-12-17 10:00:00';

    private MockClock $clock;

    private InMemoryCallLog $log;

    private InMemoryModelRests $rests;

    /** @var (\Closure(): void)|null ce qui arrive pendant une pause */
    private ?\Closure $meanwhile = null;

    private int $tokens = 0;

    private ?CallSlots $slots = null;

    /** @var list<string> chaque appel parti : « modèle à tant de secondes » */
    private array $asked = [];

    protected function setUp(): void
    {
        $this->clock = new MockClock(self::START);
        $this->log = new InMemoryCallLog();
        $this->rests = new InMemoryModelRests();
    }

    public function testAQuotaReachedPassesStraightToTheFallbackUnlessThePurposeAsksToWait(): void
    {
        $gateway = $this->gateway(null, ['first' => [self::quota()]]);

        self::assertSame('réponse de second', $gateway->ask(TestPurpose::Chat, self::said('Bonjour'))->getContent());
        self::assertSame(['first à 0 s', 'second à 0 s'], $this->asked);
    }

    public function testAQuotaReachedWaitsThenAsksTheSameModelAgainBeforeItsFallback(): void
    {
        $gateway = $this->gateway(['times' => 2], ['first' => [self::quota(), self::quota()]]);

        self::assertSame('réponse de first', $gateway->ask(TestPurpose::Chat, self::said('Bonjour'))->getContent());
        self::assertSame(['first à 0 s', 'first à 1.5 s', 'first à 4.5 s'], $this->asked, 'chaque pause double');
        self::assertSame([Outcome::Failed, Outcome::Failed, Outcome::Answered], array_map(static fn (CallRecord $record): Outcome => $record->outcome, $this->log->records()));
        self::assertSame([0, 0], [$this->log->records()[0]->costMicros, $this->log->records()[1]->costMicros]);
        self::assertSame([], $this->rests->all(), 'le modèle a fini par répondre');
    }

    public function testAfterItsLastTryTheFallbackServesAndTheModelCountsOnlyOneFailure(): void
    {
        $gateway = $this->gateway(['times' => 1], ['first' => [self::quota(), self::quota()]]);

        self::assertSame('réponse de second', $gateway->ask(TestPurpose::Chat, self::said('Bonjour'))->getContent());
        self::assertSame(['first à 0 s', 'first à 1.5 s', 'second à 1.5 s'], $this->asked);
        self::assertSame(1, $this->rests->all()['first']->failures);
    }

    public function testAModelWithoutAnyFallbackIsAskedAgainToo(): void
    {
        $gateway = $this->gateway(['times' => 1], ['first' => [self::quota(), self::quota(), self::quota()]], 'sorting');

        $failure = self::failureOf(static fn () => $gateway->ask(TestPurpose::Sorting, self::said('Trie')));

        self::assertInstanceOf(ModelUnavailable::class, $failure);
        self::assertCount(1, $failure->attempts, 'le modèle n\'est nommé qu\'une fois');
        self::assertSame('réponse de first', $gateway->ask(TestPurpose::Sorting, self::said('Trie'))->getContent());
    }

    public function testAStreamWaitsForTheQuotaBeforeItsFirstWord(): void
    {
        $gateway = $this->gateway(['times' => 1], ['first' => [self::quota()]]);

        $parts = iterator_to_array($gateway->stream(TestPurpose::Chat, self::said('Bonjour'))->getContent(), false);

        self::assertSame('réponse de first', implode('', array_map(static fn (TextDelta $delta): string => $delta->getText(), array_filter($parts, static fn (mixed $part): bool => $part instanceof TextDelta))));
        self::assertSame(['first à 0 s', 'first à 1.5 s'], $this->asked);
    }

    public function testEmbeddingsWaitForTheQuotaBeforeTheirFallback(): void
    {
        $gateway = $this->gateway(['times' => 1], ['gemini-embedding-2' => [self::quota()]], 'research');

        $result = $gateway->embed(TestPurpose::Research, ['Un texte']);

        self::assertCount(3072, $result->vectors[0]);
        self::assertSame(['gemini-embedding-2 à 0 s', 'gemini-embedding-2 à 1.5 s'], $this->asked);
    }

    public function testOnlyAQuotaReachedIsAskedAgain(): void
    {
        $gateway = $this->gateway(['times' => 3], ['first' => [new MockResponse('{"error":{"message":"en panne"}}', ['http_code' => 503])]]);

        $gateway->ask(TestPurpose::Chat, self::said('Bonjour'));

        self::assertSame(['first à 0 s', 'second à 0 s'], $this->asked);
    }

    public function testTheWaitTheProviderAsksForIsKept(): void
    {
        $gateway = $this->gateway(['times' => 1], ['first' => [self::quota(['retry-after: 4'])]]);

        $gateway->ask(TestPurpose::Chat, self::said('Bonjour'));

        self::assertSame(['first à 0 s', 'first à 4 s'], $this->asked);
    }

    public function testAWaitLongerThanWhatIsLeftIsNotStarted(): void
    {
        $gateway = $this->gateway(['times' => 1], ['first' => [self::quota(['retry-after: 30'])]]);

        $gateway->ask(TestPurpose::Chat, self::said('Bonjour'));

        self::assertSame(['first à 0 s', 'second à 0 s'], $this->asked, 'le secours sert aussitôt');
    }

    public function testWhileAPersonWatchesTheWholeWaitStaysUnderAFewSeconds(): void
    {
        $gateway = $this->gateway(['times' => 5], ['first' => array_map(static fn (): MockResponse => self::quota(), range(1, 6)), 'second' => [self::quota()]]);

        self::assertInstanceOf(ModelUnavailable::class, self::failureOf(static fn () => $gateway->ask(TestPurpose::Chat, self::said('Bonjour'))));
        self::assertSame(['first à 0 s', 'first à 1.5 s', 'first à 4.5 s', 'second à 4.5 s'], $this->asked, 'la borne vaut pour tous les modèles ensemble');
    }

    public function testWorkThatNobodyWatchesWaitsUpToAMinute(): void
    {
        $gateway = $this->gateway(['times' => 1], ['first' => [self::quota(['retry-after: 30'])]]);

        $gateway->ask(TestPurpose::Chat, self::said('Bonjour'), context: new CallContext(background: true));

        self::assertSame(['first à 0 s', 'first à 30 s'], $this->asked);
    }

    public function testAnAnswerMadeByAWorkerIsStillAwaitedByThePerson(): void
    {
        $gateway = $this->gateway(['times' => 1], ['first' => [self::quota(['retry-after: 30'])]]);

        $gateway->ask(TestPurpose::Chat, self::said('Bonjour'), context: new CallContext(away: true));

        self::assertSame(['first à 0 s', 'second à 0 s'], $this->asked);
    }

    public function testAPauseTooLongForAPersonWhoWaitsIsMentioned(): void
    {
        $told = static fn (array $retry): string => implode("\n", SettingsFaults::warnings(self::document($retry), new \DateTimeImmutable(self::START)));

        self::assertStringContainsString('L\'usage « chat » attend 10 s avant un nouvel essai quand le quota est atteint, mais 5 s au plus quand une personne attend la réponse', $told(['times' => 1, 'seconds' => 10]));
        self::assertSame('', $told(['times' => 1, 'seconds' => 10, 'longest' => 20]));
        self::assertSame('', $told(['times' => 1]));
    }

    public function testThePurposeMaySayHowLongItWaitsAtMost(): void
    {
        $gateway = $this->gateway(['times' => 1, 'seconds' => 10, 'longest' => 20], ['first' => [self::quota()]]);

        $gateway->ask(TestPurpose::Chat, self::said('Bonjour'));

        self::assertSame(['first à 0 s', 'first à 10 s'], $this->asked);
    }

    public function testAQuickPassNeverWaitsForAQuota(): void
    {
        $gateway = $this->gateway(['times' => 1], ['first' => [self::quota()]], quick: 'standard');

        $gateway->ask(TestPurpose::Chat, self::said('Bonjour'), context: new CallContext(quick: true));

        self::assertSame(['first à 0 s', 'second à 0 s'], $this->asked);
    }

    public function testTheTriesAPurposeMakesForAQuotaDoNotUseUpTheCallsOfThePerson(): void
    {
        $context = new CallContext(account: '12');
        $gateway = $this->gateway(['times' => 2], ['first' => [self::quota(), self::quota()]], ceilings: ['person_hourly' => 2]);

        $gateway->ask(TestPurpose::Chat, self::said('Bonjour'), context: $context);
        $gateway->ask(TestPurpose::Chat, self::said('Bonjour'), context: $context);

        self::assertCount(4, $this->asked);
        $settings = Settings::fromDocument(self::document(['times' => 2]));
        self::assertSame([2, 2], [new HourlyCalls($this->log)->of('12', $settings, $this->clock->now()), new HourlyCalls($this->log)->most($settings, $this->clock->now())], 'l\'écran des limites compte comme la limite');
        self::assertInstanceOf(CeilingReached::class, self::failureOf(static fn () => $gateway->ask(TestPurpose::Chat, self::said('Bonjour'), context: $context)));
    }

    public function testDemandsThatWaitForAQuotaNeverSpendPastACeiling(): void
    {
        $this->tokens = 1_000_000;
        $gateway = $this->gateway(['times' => 1], ['first' => array_map(static fn (): MockResponse => self::quota(), range(1, 30))], ceilings: ['daily' => 1.0]);

        $ends = $this->overlapping($gateway, 30);

        self::assertCount(30, $ends);
        self::assertCount(1, array_filter($ends, is_null(...)), 'une seule est servie, le plafond atteint arrête les autres à leur réveil');
        self::assertSame(1_000_000, array_sum(array_map(static fn (CallRecord $record): int => $record->costMicros, $this->log->records())));
    }

    public function testDemandsThatWaitForAQuotaNeverPassTheCallsPerHourOfThePerson(): void
    {
        $gateway = $this->gateway(['times' => 1], ['first' => array_map(static fn (): MockResponse => self::quota(), range(1, 30))], ceilings: ['person_hourly' => 2]);

        self::assertCount(2, array_filter($this->overlapping($gateway, 30), is_null(...)));
    }

    public function testTheEstimateOfACallIsCheckedAgainAfterItsWait(): void
    {
        $this->tokens = 1_000_000;
        $gateway = $this->gateway(['times' => 1], ['first' => [self::quota()]], ceilings: ['daily' => 2.0]);
        $this->meanwhile = function () use ($gateway): void {
            $this->meanwhile = null;
            $gateway->ask(TestPurpose::Sorting, self::said('Trie'));
        };

        self::assertInstanceOf(CeilingReached::class, self::failureOf(static fn () => $gateway->ask(TestPurpose::Chat, self::said('Bonjour'), [Gateway::ESTIMATE => 1.5])));
        self::assertCount(2, $this->asked);
        self::assertSame(1, $this->rests->all()['first']->failures ?? null, 'le quota atteint reste compté au modèle');
    }

    public function testADemandThatFailsOnAQuotaCountsOnceForThePerson(): void
    {
        $gateway = $this->gateway(['times' => 1], ['first' => array_map(static fn (): MockResponse => self::quota(), range(1, 100)), 'second' => []], 'sorting', ceilings: ['person_hourly' => 2]);
        $ends = [];

        foreach (range(1, 50) as $demand) {
            $ends[] = self::failureOf(static fn () => $gateway->ask(TestPurpose::Sorting, self::said('Trie'), context: new CallContext(account: '12')));
        }

        self::assertCount(2, array_filter($ends, static fn (?\Throwable $end): bool => $end instanceof ModelUnavailable));
        self::assertCount(48, array_filter($ends, static fn (?\Throwable $end): bool => $end instanceof CeilingReached));
        self::assertCount(4, $this->asked);
        self::assertSame(['rate_limited_retried', 'rate_limited'], array_map(static fn (CallRecord $record): ?string => $record->error, \array_slice($this->log->records(), 0, 2)));
        self::assertSame('Le quota du fournisseur était atteint : le même modèle a été redemandé après une pause', AdminScreen::reason('rate_limited_retried')['reason']);
    }

    public function testADemandThatWaitsKeepsItsPlaceAmongThoseOfThePerson(): void
    {
        $this->slots = new CallSlots(new ArrayAdapter());
        $gateway = $this->gateway(['times' => 1], ['first' => array_map(static fn (): MockResponse => self::quota(), range(1, 30))], ceilings: ['daily' => 1000.0]);

        $ends = $this->overlapping($gateway, 30);

        self::assertCount(CallSlots::PER_PERSON, array_filter($ends, is_null(...)));
        self::assertCount(30 - CallSlots::PER_PERSON, array_filter($ends, static fn (?\Throwable $end): bool => $end instanceof CeilingReached));

        foreach (range(0, CallSlots::PER_PERSON) as $demand) {
            self::assertNotInstanceOf(CeilingReached::class, self::failureOf(static fn () => $gateway->ask(TestPurpose::Chat, self::said('Bonjour'), context: new CallContext(account: '12'))), 'chaque place est rendue');
        }
    }

    public function testTheLongestWaitEndsWellBeforeAnAnswerIsTakenForGone(): void
    {
        $longest = new \ReflectionClassConstant(QuotaRetry::class, 'LONGEST')->getValue();
        $trial = new \ReflectionClassConstant(Gateway::class, 'TRIAL_HOLD')->getValue();
        self::assertIsString($trial);
        self::assertLessThanOrEqual(Chat::GONE_AFTER / 2, $longest, 'sinon la personne refait une réponse qui se réveille ensuite');
        self::assertLessThanOrEqual(new \DateTimeImmutable('@0')->add(new \DateInterval($trial))->getTimestamp(), $longest, 'sinon un autre appel réessaie aussi le modèle mis de côté');
        self::assertEquals(QuotaRetry::LONGEST, self::document(['times' => 1, 'longest' => QuotaRetry::LONGEST])['purposes']['chat']['quota_retry']['longest']);

        $this->expectException(InvalidConfigurationException::class);
        self::document(['times' => 1, 'longest' => QuotaRetry::LONGEST + 1]);
    }

    public function testWithoutTheSettingAFailedCallStillCountsForThePerson(): void
    {
        $context = new CallContext(account: '12');
        $gateway = $this->gateway(null, ['first' => [self::quota()]], ceilings: ['person_hourly' => 2]);

        $gateway->ask(TestPurpose::Chat, self::said('Bonjour'), context: $context);

        self::assertInstanceOf(CeilingReached::class, self::failureOf(static fn () => $gateway->ask(TestPurpose::Chat, self::said('Bonjour'), context: $context)));
    }

    public function testTheSettingIsAbsentUntilItIsWrittenAndNullTurnsItOff(): void
    {
        self::assertArrayNotHasKey('quota_retry', self::document(null)['purposes']['chat']);
        self::assertArrayNotHasKey('quota_retry', SettingsSchema::normalize(['roles' => [], 'models' => [], 'purposes' => ['chat' => ['quota_retry' => null]]])['purposes']['chat']);
        self::assertEquals(['times' => 2, 'seconds' => 1.5, 'longest' => null], self::document(['times' => 2])['purposes']['chat']['quota_retry']);

        $this->expectException(InvalidConfigurationException::class);
        self::document(['times' => 50]);
    }

    public function testAWaitThatCouldNeverHappenIsRefused(): void
    {
        $faults = SettingsFaults::of(self::document(['times' => 1, 'seconds' => 10, 'longest' => 5]), TestPurpose::class, ['ovh']);

        self::assertContains('L\'usage « chat » attend 10 s avant un nouvel essai quand le quota est atteint, mais 5 s au plus en tout : il ne réessaierait jamais.', $faults);
    }

    private static function said(string $text): MessageBag
    {
        return new MessageBag(Message::ofUser($text));
    }

    /**
     * @param list<string> $headers
     */
    private static function quota(array $headers = []): MockResponse
    {
        return new MockResponse('{"error":{"message":"Too many requests"}}', ['http_code' => 429, 'response_headers' => $headers]);
    }

    /**
     * @param ?array<string, mixed> $retry
     * @param array<string, mixed>  $ceilings
     *
     * @return array<string, mixed>
     */
    private static function document(?array $retry, string $purpose = 'chat', ?string $quick = null, array $ceilings = []): array
    {
        $model = ['platform' => 'ovh', 'family' => 'openai', 'region' => 'eu', 'prices' => [['since' => '2026-01-01', 'currency' => 'USD', 'input' => 1.0, 'output' => 10.0]]];

        return SettingsSchema::normalize([
            'roles' => [
                'light' => ['model' => 'first'],
                'standard' => ['model' => 'first', 'fallbacks' => ['second']],
                'strong' => ['model' => 'gemini-embedding-2'],
            ],
            'models' => ['first' => $model, 'second' => $model, 'gemini-embedding-2' => $model],
            'ceilings' => $ceilings,
            'purposes' => [$purpose => ['quick' => $quick] + (null === $retry ? [] : ['quota_retry' => $retry])],
        ]);
    }

    /**
     * @param ?array<string, mixed>             $retry
     * @param array<string, list<MockResponse>> $answers  ce que chaque modèle répond d'abord ; ensuite, il sert l'appel
     * @param array<string, mixed>              $ceilings
     */
    private function gateway(?array $retry, array $answers, string $purpose = 'chat', ?string $quick = null, array $ceilings = []): Gateway
    {
        $store = new InMemorySettingsStore();
        $store->add(new SettingsVersion('v1', $this->clock->now(), 'test', null, self::document($retry, $purpose, $quick, $ceilings)));

        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$answers): MockResponse {
            $body = json_decode((string) $options['body'], true, flags: \JSON_THROW_ON_ERROR);
            $model = $body['model'];
            $this->asked[] = $model.' à '.round((float) $this->clock->now()->format('U.u') - (float) new \DateTimeImmutable(self::START, $this->clock->now()->getTimezone())->format('U.u'), 3).' s';

            if ([] !== ($answers[$model] ?? [])) {
                return array_shift($answers[$model]);
            }

            if ('gemini-embedding-2' === $model) {
                return new MockResponse(json_encode(['object' => 'list', 'data' => [['object' => 'embedding', 'index' => 0, 'embedding' => array_fill(0, 3072, 0.1)]]], \JSON_THROW_ON_ERROR), ['response_headers' => ['content-type' => 'application/json']]);
            }

            if (true === ($body['stream'] ?? false)) {
                return new MockResponse('data: {"choices":[{"index":0,"delta":{"content":"réponse de '.$model.'"},"finish_reason":"stop"}]}'."\n\ndata: [DONE]\n\n", ['response_headers' => ['content-type' => 'text/event-stream']]);
            }

            return new MockResponse(json_encode(['usage' => ['prompt_tokens' => $this->tokens, 'completion_tokens' => 0, 'total_tokens' => $this->tokens], 'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => 'réponse de '.$model], 'finish_reason' => 'stop']]], \JSON_THROW_ON_ERROR), ['response_headers' => ['content-type' => 'application/json']]);
        });
        $platform = Factory::createPlatform('https://ia.test', 'cle', $client);

        return new Gateway($store, new ServiceLocator(['ovh' => static fn () => $platform]), new Ceilings($this->log, $this->clock), $this->log, new BusyClock($this->clock, fn (): mixed => null === $this->meanwhile ? null : ($this->meanwhile)()), rests: $this->rests, slots: $this->slots);
    }

    /**
     * Lance ces demandes de la même personne l'une pendant la pause de l'autre, et rend ce que chacune devient.
     *
     * @return list<?\Throwable>
     */
    private function overlapping(Gateway $gateway, int $asked): array
    {
        $started = 0;
        $ends = [];
        $ask = static function () use (&$started, &$ends, $gateway): void {
            ++$started;
            $ends[] = self::failureOf(static fn () => $gateway->ask(TestPurpose::Chat, self::said('Bonjour'), context: new CallContext(account: '12')));
        };
        $this->meanwhile = static function () use (&$started, $asked, $ask): void {
            while ($started < $asked) {
                $ask();
            }
        };

        while ($started < $asked) {
            $ask();
        }

        $this->meanwhile = null;

        return $ends;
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
