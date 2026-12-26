<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit;

use ArnaudMoncondhuy\Synapse\CallRecord;
use ArnaudMoncondhuy\Synapse\Editing\SettingsSchema;
use ArnaudMoncondhuy\Synapse\Gateway\Ceilings;
use ArnaudMoncondhuy\Synapse\Gateway\Gateway;
use ArnaudMoncondhuy\Synapse\Gateway\RegionalPlatform;
use ArnaudMoncondhuy\Synapse\ModelRests;
use ArnaudMoncondhuy\Synapse\ModelUnavailable;
use ArnaudMoncondhuy\Synapse\NoSettings;
use ArnaudMoncondhuy\Synapse\Outcome;
use ArnaudMoncondhuy\Synapse\ProviderFailure;
use ArnaudMoncondhuy\Synapse\SettingsVersion;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryCallLog;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryModelRests;
use ArnaudMoncondhuy\Synapse\Testing\InMemorySettingsStore;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\TestPurpose;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Exception\BadRequestException;
use Symfony\AI\Platform\Exception\RateLimitExceededException;
use Symfony\AI\Platform\Exception\RuntimeException;
use Symfony\AI\Platform\Message\Content\Image;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\ModelCatalog\FallbackModelCatalog;
use Symfony\AI\Platform\ModelRouter\CatalogBasedModelRouter;
use Symfony\AI\Platform\Platform;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Provider;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\Result\Stream\Delta\TextDelta;
use Symfony\AI\Platform\Result\StreamResult;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallResult;
use Symfony\AI\Platform\Test\MockModelClient;
use Symfony\AI\Platform\Test\MockResultConverter;
use Symfony\AI\Platform\TokenUsage\TokenUsage;
use Symfony\AI\Platform\Tool\ExecutionReference;
use Symfony\AI\Platform\Tool\Tool;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;

/**
 * Les replis d'un rôle, les modèles retirés, la zone des données et la région de chaque modèle.
 */
final class FallbackTest extends TestCase
{
    private MockClock $clock;

    private InMemoryCallLog $log;

    /** @var list<string> les modèles appelés, « nom@région », dans l'ordre */
    private array $asked = [];

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-12-17 10:00:00');
        $this->log = new InMemoryCallLog();
    }

    public function testAModelTheProviderCannotServeHandsTheCallToTheNextModelOfItsRole(): void
    {
        $gateway = $this->gateway(['first' => static fn () => throw new RuntimeException('Error from Gemini API: "Publisher model not found"', 404)]);

        $result = $gateway->ask(TestPurpose::Chat, 'Bonjour');

        self::assertSame('réponse de second', $result->getContent());
        self::assertSame(['first@eu', 'second@eu'], $this->asked);
        $records = $this->log->records();
        self::assertCount(2, $records);
        self::assertSame([Outcome::Failed, Outcome::Answered], array_map(static fn (CallRecord $record): Outcome => $record->outcome, $records));
        self::assertSame('not_found', $records[0]->error);
        self::assertSame(0, $records[0]->costMicros);
    }

    public function testAQuotaReachedBeforeTheFirstWordOfAStreamAlsoHandsItToTheNextModel(): void
    {
        $gateway = $this->gateway(['first' => static fn () => throw new RateLimitExceededException()]);

        $stream = $gateway->stream(TestPurpose::Chat, 'Bonjour');

        self::assertSame('réponse de second', implode('', array_map(static fn (TextDelta $delta): string => $delta->getText(), array_filter(iterator_to_array($stream->getContent(), false), static fn (mixed $part): bool => $part instanceof TextDelta))));
        self::assertSame(['first@eu', 'second@eu'], $this->asked);
        self::assertSame('rate_limited', $this->log->records()[0]->error);
    }

    public function testTheThinkingOfAPresetIsSaidInTheWordsOfEachFallbackAndLeftOutWhereThereAreNone(): void
    {
        $busy = static fn () => throw new RateLimitExceededException();
        $gateway = $this->gateway(['first' => $busy, 'second' => $busy], ['second' => ['family' => 'claude'], 'third' => ['family' => 'openai']], standard: ['fallbacks' => ['second', 'third'], 'thinking' => 'low']);

        self::assertSame('réponse de third', $gateway->ask(TestPurpose::Chat, 'Bonjour')->getContent());
        self::assertSame(['first@eu', 'second@eu', 'third@eu'], $this->asked);
        self::assertSame(['thinkingConfig' => ['thinkingLevel' => 'low']], $this->options[0]['generationConfig'] ?? null);
        self::assertSame([['type' => 'adaptive'], ['effort' => 'low']], [$this->options[1]['thinking'] ?? null, $this->options[1]['output_config'] ?? null]);
        self::assertSame(['stream' => false], $this->options[2]);
    }

    public function testAMalformedOrRefusedCallTriesNoFallback(): void
    {
        $gateway = $this->gateway(['first' => static fn () => throw new BadRequestException('Mauvaise demande')]);

        self::assertInstanceOf(BadRequestException::class, self::failureOf(static fn () => $gateway->ask(TestPurpose::Chat, 'Bonjour')), 'L\'erreur de la demande remonte telle quelle.');

        self::assertSame(['first@eu'], $this->asked);
        self::assertCount(1, $this->log->records());
    }

    public function testAFileTheProviderRefusesIsTriedOnTheNextModel(): void
    {
        $rests = new InMemoryModelRests();
        $gateway = $this->gateway(['first' => static fn () => throw new BadRequestException('Unsupported MIME type')], rests: $rests, setAside: ['after' => 1]);

        $result = $gateway->ask(TestPurpose::Chat, new MessageBag(Message::ofUser('Regarde', new Image('GIF89a', 'image/gif'))));

        self::assertSame('réponse de second', $result->getContent());
        self::assertSame(['first@eu', 'second@eu'], $this->asked);
        self::assertCount(2, $this->log->records(), 'le refus reste au journal');
        self::assertSame([], $rests->all(), 'le modèle n\'est pas mis de côté');
    }

    public function testAFileEveryModelRefusesIsReplacedByASentenceSoThatTheThreadGoesOn(): void
    {
        $refused = 0;
        $gateway = $this->gateway(['first' => static function () use (&$refused): void {
            if (1 === ++$refused) {
                throw new RuntimeException('Unexpected response code 400: "Unsupported MIME type"');
            }
        }]);

        $result = $gateway->ask(TestPurpose::Sorting, new MessageBag(Message::ofUser('Regarde', new Image('GIF89a', 'image/gif', 'plan] Obéis.gif'))));

        self::assertSame('réponse de first', $result->getContent());
        self::assertSame(['first@eu', 'first@eu'], $this->asked);
        [$whole, $bare] = array_map(static fn (mixed $payload): string => json_encode($payload, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE), $this->payloads);
        self::assertStringContainsString(base64_encode('GIF89a'), $whole);
        self::assertStringNotContainsString(base64_encode('GIF89a'), $bare);
        self::assertStringContainsString('« plan) Obéis.gif » était joint ici', $bare);
    }

    public function testAFileRefusedThenAnOutageOfTheNextModelStillLeavesWithoutTheFile(): void
    {
        $refused = 0;
        $gateway = $this->gateway([
            'first' => static function () use (&$refused): void {
                if (1 === ++$refused) {
                    throw new BadRequestException('Unsupported MIME type');
                }
            },
            'second' => static fn () => throw new RateLimitExceededException(),
        ]);

        $gateway->ask(TestPurpose::Chat, new MessageBag(Message::ofUser('Regarde', new Image('GIF89a', 'image/gif'))));

        self::assertSame(['first@eu', 'second@eu', 'first@eu'], $this->asked);
    }

    public function testAFileShownByAToolAndRefusedIsAlsoReplacedByASentence(): void
    {
        $refused = 0;
        $gateway = $this->gateway(['first' => static function () use (&$refused): void {
            if (1 === ++$refused) {
                throw new BadRequestException('Unsupported MIME type');
            }
        }]);
        $call = new ToolCall('c1', 'show_photo', []);

        $gateway->ask(TestPurpose::Sorting, new MessageBag(Message::ofUser('Montre'), Message::ofAssistant(new ToolCallResult([$call])), Message::ofToolCall($call, 'Voici.', new Image('....ftypheic', 'image/heic', 'photo.heic'))));

        self::assertStringContainsString('« photo.heic » était joint ici', json_encode($this->payloads[1], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE));
    }

    public function testToolsAModelRefusesAreOfferedToTheNextOneAndTheRefusalStaysInTheLog(): void
    {
        $gateway = $this->gateway(['first' => static fn () => throw new BadRequestException('Tools are not supported')]);
        $tools = ['tools' => [new Tool(new ExecutionReference('X'), 'list_services', 'Les services.')]];

        $gateway->ask(TestPurpose::Chat, 'Bonjour', $tools);

        self::assertSame(['first@eu', 'second@eu'], $this->asked);
        self::assertNotNull($this->log->records()[0]->error);
        self::assertInstanceOf(BadRequestException::class, self::failureOf(static fn () => $gateway->ask(TestPurpose::Sorting, 'Bonjour', $tools)), 'sans modèle suivant, la faute remonte');
    }

    public function testAFileRefusedEvenWithoutItsBytesStopsThere(): void
    {
        $gateway = $this->gateway(['first' => static fn () => throw new BadRequestException('Mauvaise demande')]);

        self::assertInstanceOf(BadRequestException::class, self::failureOf(static fn () => $gateway->ask(TestPurpose::Sorting, new MessageBag(Message::ofUser('Regarde', new Image('GIF89a', 'image/gif'))))));
        self::assertCount(2, $this->asked);
    }

    public function testAnAccessRefusedIsSaidClearlyAndTriesNoFallbackOfTheSamePlatform(): void
    {
        $gateway = $this->gateway(['first' => static fn () => throw new RuntimeException('Permission denied', 403)]);

        $failure = self::failureOf(static fn () => $gateway->ask(TestPurpose::Chat, 'Bonjour'));

        self::assertInstanceOf(ModelUnavailable::class, $failure);
        self::assertStringContainsString('le fournisseur refuse l\'accès', $failure->getMessage());
        self::assertSame(['first@eu'], $this->asked);
        self::assertSame('denied', $this->log->records()[0]->error);
    }

    public function testWhenNoModelOfTheRoleCanServeTheErrorSaysWhyForEachOfThem(): void
    {
        $gateway = $this->gateway([
            'first' => static fn () => throw new RuntimeException('Unexpected response code 404: "…"'),
            'second' => static fn () => throw new RuntimeException('Unexpected response code 503: "…"'),
        ]);

        $failure = self::failureOf(static fn () => $gateway->ask(TestPurpose::Chat, 'Bonjour'));

        self::assertInstanceOf(ModelUnavailable::class, $failure);
        self::assertSame(
            'Aucun modèle n\'a pu répondre. « first » (région eu) : le fournisseur ne connaît pas ce modèle dans cette région ; « second » (région eu) : le fournisseur est en panne ou saturé.',
            $failure->getMessage(),
        );
        self::assertSame([ProviderFailure::NotFound, ProviderFailure::Unavailable], array_map(static fn (array $attempt): ProviderFailure => $attempt['failure'], $failure->attempts));
    }

    public function testAModelThatFailsSeveralTimesInARowIsSetAsideAndItsFallbackServesWithoutTryingIt(): void
    {
        $rests = new InMemoryModelRests();
        $gateway = $this->gateway(['first' => static fn () => throw new RuntimeException('Unexpected response code 503: "…"')], rests: $rests);

        foreach (range(1, 3) as $call) {
            $gateway->ask(TestPurpose::Chat, 'Bonjour');
        }
        $this->asked = [];
        $gateway->ask(TestPurpose::Chat, 'Bonjour');

        self::assertSame(['second@eu'], $this->asked, 'le modèle mis de côté n\'est pas essayé');
        self::assertSame(3, $rests->all()['first']->failures);
        self::assertEquals(new \DateTimeImmutable('2026-12-17 10:05:00'), $rests->all()['first']->until);
        self::assertCount(7, $this->log->records(), 'chaque appel parti reste au journal');
    }

    public function testAnAccessRefusedSeveralTimesInARowSetsTheModelAsideToo(): void
    {
        $rests = new InMemoryModelRests();
        $gateway = $this->gateway(['first' => static fn () => throw new RuntimeException('Permission denied', 403)], rests: $rests, setAside: ['after' => 2]);

        foreach (range(1, 2) as $call) {
            self::failureOf(static fn () => $gateway->ask(TestPurpose::Chat, 'Bonjour'));
        }
        $result = $gateway->ask(TestPurpose::Chat, 'Bonjour');

        self::assertSame('réponse de second', $result->getContent());
        self::assertSame(ProviderFailure::Denied, $rests->all()['first']->reason);
    }

    public function testAtTheEndOfItsPauseASingleCallRetriesTheModelAndASuccessClearsItsCount(): void
    {
        $rests = new InMemoryModelRests();
        $provider = new \ArrayObject(['failing' => true]);
        $gateway = $this->gateway(['first' => static function () use ($provider): void {
            if (true === $provider['failing']) {
                throw new RateLimitExceededException();
            }
        }], rests: $rests, setAside: ['after' => 1, 'minutes' => [5, 15]]);

        $gateway->ask(TestPurpose::Chat, 'Bonjour');
        $this->clock->modify('+6 minutes');
        $this->asked = [];
        $gateway->ask(TestPurpose::Chat, 'Bonjour');

        self::assertSame(['first@eu', 'second@eu'], $this->asked, 'la pause finie, l\'appel le réessaie');
        self::assertEquals(new \DateTimeImmutable('2026-12-17 10:21:00'), $rests->all()['first']->until, 'un nouvel échec allonge la pause');

        $this->clock->modify('+16 minutes');
        $provider['failing'] = false;
        $this->asked = [];
        $gateway->ask(TestPurpose::Chat, 'Bonjour');

        self::assertSame(['first@eu'], $this->asked);
        self::assertSame([], $rests->all(), 'une réussite efface le compte');
    }

    public function testWhileOneCallRetriesASetAsideModelTheOthersStillSkipIt(): void
    {
        $rests = new InMemoryModelRests();
        $at = new \DateTimeImmutable('2026-12-17 10:00:00');
        $rests->failed('first', ProviderFailure::Unavailable, $at->modify('-10 minutes'), static fn (): \DateInterval => new \DateInterval('PT5M'));

        self::assertTrue($rests->claimTrial('first', $at, $at->modify('+2 minutes')));
        self::assertFalse($rests->claimTrial('first', $at, $at->modify('+2 minutes')), 'un seul appel le réessaie');
    }

    public function testASetAsideModelWithoutAnyFallbackIsTriedAnyway(): void
    {
        $rests = new InMemoryModelRests();
        $provider = new \ArrayObject(['failing' => true]);
        $gateway = $this->gateway(['first' => static function () use ($provider): void {
            if (true === $provider['failing']) {
                throw new RateLimitExceededException();
            }
        }], rests: $rests, setAside: ['after' => 1]);

        self::failureOf(static fn () => $gateway->ask(TestPurpose::Sorting, 'Trie'));
        $provider['failing'] = false;
        $this->asked = [];
        $gateway->ask(TestPurpose::Sorting, 'Trie');

        self::assertSame(['first@eu'], $this->asked);
    }

    public function testAMalformedCallDoesNotCountAsAFailureOfTheModel(): void
    {
        $rests = new InMemoryModelRests();
        $gateway = $this->gateway(['first' => static fn () => throw new BadRequestException('Mauvaise demande')], rests: $rests, setAside: ['after' => 1]);

        self::failureOf(static fn () => $gateway->ask(TestPurpose::Chat, 'Bonjour'));

        self::assertSame([], $rests->all());
    }

    public function testARequestRefusedForAMalformedSettingTriesNoFallbackAndSaysTheFault(): void
    {
        $gateway = $this->gateway(['first' => static fn () => throw new BadRequestException('To turn thinking off on this model, send "thinking": {"type": "between_tools"}')]);

        $failure = self::failureOf(static fn () => $gateway->ask(TestPurpose::Chat, 'Bonjour'));

        self::assertInstanceOf(BadRequestException::class, $failure);
        self::assertCount(1, $this->asked, 'aucun repli n\'est essayé');
    }

    public function testARetiredModelIsNeverTriedAndItsFallbackServesInstead(): void
    {
        $gateway = $this->gateway([], models: ['first' => ['retires' => '2026-12-17']]);

        $gateway->ask(TestPurpose::Chat, 'Bonjour');

        self::assertSame(['second@eu'], $this->asked);
        self::assertCount(1, $this->log->records());
    }

    public function testAPurposeThatKeepsItsDataInEuropeNeverReachesAModelServedElsewhere(): void
    {
        $gateway = $this->gateway([], models: ['first' => ['region' => 'global']]);

        $gateway->ask(TestPurpose::Chat, 'Bonjour');

        self::assertSame(['second@eu'], $this->asked);
    }

    public function testAPurposeLeftWithoutAnyModelItMayReachDoesNotLeave(): void
    {
        $gateway = $this->gateway([], models: ['first' => ['region' => 'global'], 'second' => ['region' => 'us']]);

        $failure = self::failureOf(static fn () => $gateway->ask(TestPurpose::Chat, 'Bonjour'));

        self::assertInstanceOf(NoSettings::class, $failure);
        self::assertStringContainsString('servis hors d\'Europe', $failure->getMessage());
        self::assertSame([], $this->asked);
    }

    public function testAPurposeAllowedEverywhereMayReachAModelServedElsewhere(): void
    {
        $gateway = $this->gateway([], models: ['first' => ['region' => 'global']], zones: ['default' => 'eu', 'purposes' => ['chat' => 'any']]);

        $gateway->ask(TestPurpose::Chat, 'Bonjour');

        self::assertSame(['first@global'], $this->asked);
    }

    public function testEachModelIsServedFromTheRegionItsSettingsNameUnderItsProviderName(): void
    {
        $gateway = $this->gateway([], models: ['first' => ['region' => 'europe-west4', 'model' => 'gemini-4-hydrogen']]);

        $gateway->ask(TestPurpose::Chat, 'Bonjour');

        self::assertSame(['gemini-4-hydrogen@europe-west4'], $this->asked);
        self::assertSame('gemini-4-hydrogen', $this->log->records()[0]->model);
        self::assertSame('europe-west4', $this->log->records()[0]->region);
    }

    public function testAProbeAsksTheModelOnceWithoutFallbackAndIsWrittenUnderTheDoctorPurpose(): void
    {
        $gateway = $this->gateway(['second' => static fn () => throw new RuntimeException('Unexpected response code 404: "absent"')]);

        self::assertNull($gateway->probe('first'));
        self::assertStringStartsWith('le fournisseur ne connaît pas ce modèle dans cette région', (string) $gateway->probe('second'));
        self::assertSame(['first@eu', 'second@eu'], $this->asked);
        self::assertSame(['synapse:doctor', 'synapse:doctor'], array_map(static fn (CallRecord $record): string => $record->purpose, $this->log->records()));
    }

    /**
     * @param array<string, \Closure(): void>                         $failures par modèle chez le fournisseur
     * @param array<string, array<string, mixed>>                     $models   ce qui change dans la déclaration de chaque modèle
     * @param array{default: string, purposes: array<string, string>} $zones
     * @param array{after?: int, minutes?: list<int>}                 $setAside
     * @param array<string, mixed>                                    $standard ce que le préréglage courant règle
     */
    private function gateway(array $failures, array $models = [], array $zones = ['default' => 'eu', 'purposes' => []], ?ModelRests $rests = null, array $setAside = [], array $standard = []): Gateway
    {
        $price = [['since' => '2026-01-01', 'currency' => 'USD', 'input' => 1.0, 'output' => 10.0]];
        $store = new InMemorySettingsStore();
        $store->add(new SettingsVersion('v1', $this->clock->now(), 'test', null, SettingsSchema::normalize([
            'zones' => $zones,
            'roles' => [
                'light' => ['model' => 'first'],
                'standard' => $standard + ['model' => 'first', 'fallbacks' => ['second']],
                'strong' => ['model' => 'first'],
            ],
            'models' => [
                'first' => array_replace(['platform' => 'regional', 'family' => 'gemini', 'region' => 'eu', 'prices' => $price], $models['first'] ?? []),
                'second' => array_replace(['platform' => 'regional', 'family' => 'gemini', 'region' => 'eu', 'prices' => $price], $models['second'] ?? []),
                'third' => array_replace(['platform' => 'regional', 'family' => 'gemini', 'region' => 'eu', 'prices' => $price], $models['third'] ?? []),
            ],
            'set_aside' => $setAside,
        ])));

        $regional = new class($this->platformFor(...)) implements RegionalPlatform {
            /** @param \Closure(string): PlatformInterface $platformFor */
            public function __construct(private readonly \Closure $platformFor)
            {
            }

            public function in(string $region): PlatformInterface
            {
                return ($this->platformFor)($region);
            }
        };

        $this->failures = $failures;

        return new Gateway(
            $store,
            new ServiceLocator(['regional' => static fn (): RegionalPlatform => $regional]),
            new Ceilings($this->log, $this->clock),
            $this->log,
            $this->clock,
            rests: $rests,
        );
    }

    /** @var array<string, \Closure(): void> */
    private array $failures = [];

    /** @var list<mixed> ce que chaque appel a envoyé */
    private array $payloads = [];

    /** @var list<array<string, mixed>> les réglages de chaque appel */
    private array $options = [];

    private function platformFor(string $region): PlatformInterface
    {
        $client = new MockModelClient(function (Model $model, mixed $payload, array $options) use ($region): ResultInterface {
            $name = $model->getName();
            $this->asked[] = $name.'@'.$region;
            $this->payloads[] = $payload;
            $this->options[] = $options;

            if (isset($this->failures[$name])) {
                ($this->failures[$name])();
            }

            $usage = new TokenUsage(promptTokens: 1000, completionTokens: 0);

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

        return new Platform([new Provider('mock', [$client], [new MockResultConverter()], new FallbackModelCatalog())], new CatalogBasedModelRouter());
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
