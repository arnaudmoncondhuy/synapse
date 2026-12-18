<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit;

use ArnaudMoncondhuy\Synapse\CallContext;
use ArnaudMoncondhuy\Synapse\CallLog;
use ArnaudMoncondhuy\Synapse\CallRecord;
use ArnaudMoncondhuy\Synapse\Capability;
use ArnaudMoncondhuy\Synapse\CeilingReached;
use ArnaudMoncondhuy\Synapse\Currency;
use ArnaudMoncondhuy\Synapse\Editing\SettingsSchema;
use ArnaudMoncondhuy\Synapse\Feature;
use ArnaudMoncondhuy\Synapse\FeatureChoice;
use ArnaudMoncondhuy\Synapse\Features;
use ArnaudMoncondhuy\Synapse\Gateway\Ceilings;
use ArnaudMoncondhuy\Synapse\Gateway\Gateway;
use ArnaudMoncondhuy\Synapse\ImageMetadata;
use ArnaudMoncondhuy\Synapse\NoSettings;
use ArnaudMoncondhuy\Synapse\Outcome;
use ArnaudMoncondhuy\Synapse\Role;
use ArnaudMoncondhuy\Synapse\Safeguards;
use ArnaudMoncondhuy\Synapse\SettingsVersion;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryCallLog;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryFeatureChoices;
use ArnaudMoncondhuy\Synapse\Testing\InMemorySettingsStore;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\FailingCallLog;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\TestPurpose;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\UnreadableConverter;
use ArnaudMoncondhuy\Synapse\UncleanableImage;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\NullLogger;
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
use Symfony\AI\Platform\Test\MockModelClient;
use Symfony\AI\Platform\Test\MockResultConverter;
use Symfony\AI\Platform\TokenUsage\TokenUsage;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;

final class GatewayTest extends TestCase
{
    private MockClock $clock;

    private InMemoryCallLog $log;

    private MockModelClient $client;

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-12-17 10:00:00');
        $this->log = new InMemoryCallLog();
    }

    public function testEveryAnsweredCallIsWrittenWithItsCost(): void
    {
        $gateway = $this->gateway(static fn () => self::answer('Bonjour', new TokenUsage(promptTokens: 1000, completionTokens: 200)));

        $result = $gateway->ask(TestPurpose::Sorting, 'Trie ceci', context: new CallContext('compte-7', 'note:42'));

        self::assertSame('Bonjour', $result->getContent());
        $record = $this->onlyRecord();
        self::assertSame('sorting', $record->purpose);
        self::assertSame(Role::Light, $record->role);
        self::assertSame('gemini-test', $record->model);
        self::assertSame('global', $record->region);
        self::assertSame(Outcome::Answered, $record->outcome);
        self::assertSame(1000, $record->inputTokens);
        self::assertSame(200, $record->outputTokens);
        // 1 000 × 1 $ + 200 × 10 $, par million de tokens.
        self::assertSame(3000, $record->costMicros);
        self::assertSame(Currency::Usd, $record->currency);
        self::assertSame('compte-7', $record->account);
        self::assertSame('note:42', $record->subject);
    }

    public function testTokensServedByTheCacheArePaidAtTheCachePrice(): void
    {
        $gateway = $this->gateway(static fn () => self::answer('ok', new TokenUsage(promptTokens: 10_000, completionTokens: 0, cachedTokens: 9_000)));

        $gateway->ask(TestPurpose::Sorting, 'Même consigne que tout à l\'heure');

        $record = $this->onlyRecord();
        self::assertSame(1000, $record->inputTokens);
        self::assertSame(9000, $record->cacheReadTokens);
        // 1 000 × 1 $ + 9 000 × 0,10 $ : le cache n'est pas payé au prix de l'entrée.
        self::assertSame(1900, $record->costMicros);
    }

    public function testThinkingIsPaidAtTheOutputPrice(): void
    {
        $gateway = $this->gateway(static fn () => self::answer('ok', new TokenUsage(promptTokens: 0, completionTokens: 100, thinkingTokens: 400)));

        $gateway->ask(TestPurpose::Sorting, 'Réfléchis');

        self::assertSame(5000, $this->onlyRecord()->costMicros);
    }

    public function testACallTheProviderRejectsIsNotBilled(): void
    {
        $gateway = $this->gateway(static fn () => throw new RuntimeException('HTTP 500'));

        self::assertInstanceOf(RuntimeException::class, self::failureOf(static fn () => $gateway->ask(TestPurpose::Sorting, 'Bonjour')));

        $record = $this->onlyRecord();
        self::assertSame(Outcome::Failed, $record->outcome);
        self::assertSame(0, $record->costMicros);
        self::assertSame('RuntimeException', $record->error);
    }

    public function testAnAnswerThatArrivedIsBilledEvenWhenItCannotBeRead(): void
    {
        $platform = $this->platform(new MockModelClient('ignoré'), new UnreadableConverter(new TokenUsage(promptTokens: 1000, completionTokens: 100)));
        $gateway = $this->gatewayOn($platform);

        self::assertInstanceOf(RuntimeException::class, self::failureOf(static fn () => $gateway->ask(TestPurpose::Sorting, 'Bonjour')));

        $record = $this->onlyRecord();
        self::assertSame(Outcome::Unreadable, $record->outcome);
        self::assertSame(2000, $record->costMicros);
    }

    public function testEachRoleReachesItsOwnModelWithItsThinkingLevel(): void
    {
        $gateway = $this->gateway(static fn (Model $model) => self::answer($model->getName(), new TokenUsage(promptTokens: 1, completionTokens: 1)));

        $gateway->ask(TestPurpose::Research, 'Cherche');

        $calls = $this->client->getCalls();
        self::assertSame('claude-test', $calls[0]['model']->getName());
        self::assertSame(['type' => 'adaptive'], $calls[0]['options']['thinking']);
        self::assertSame(['effort' => 'high'], $calls[0]['options']['output_config']);
    }

    public function testTheCallerOptionsWinOverTheRoleSettings(): void
    {
        $gateway = $this->gateway(static fn () => self::answer('ok', null));

        $gateway->ask(TestPurpose::Research, 'Cherche', ['output_config' => ['effort' => 'low'], 'temperature' => 0.2]);

        $options = $this->client->getCalls()[0]['options'];
        self::assertSame(['effort' => 'low'], $options['output_config']);
        self::assertSame(0.2, $options['temperature']);
    }

    public function testACostInAnotherCurrencyIsAlsoWrittenInTheReferenceCurrency(): void
    {
        $gateway = $this->gateway(static fn () => self::answer('ok', new TokenUsage(promptTokens: 1_000_000, completionTokens: 0)));

        $gateway->ask(TestPurpose::Chat, 'Bonjour');

        $record = $this->onlyRecord();
        self::assertSame(2_000_000, $record->costMicros);
        self::assertSame(Currency::Eur, $record->currency);
        self::assertSame(2_200_000, $record->referenceCostMicros);
        self::assertSame(Currency::Usd, $record->referenceCurrency);
    }

    public function testACallIsPaidAtThePriceOfTheDayItLeaves(): void
    {
        $gateway = $this->gateway(static fn () => self::answer('ok', new TokenUsage(promptTokens: 1_000_000, completionTokens: 0)));

        $this->clock->modify('2027-05-01 10:00:00');
        $gateway->ask(TestPurpose::Sorting, 'Avant la hausse');
        $this->clock->modify('2027-07-01 10:00:00');
        $gateway->ask(TestPurpose::Sorting, 'Après la hausse');

        self::assertSame([1_000_000, 2_000_000], array_map(static fn (CallRecord $record): int => $record->costMicros, $this->log->records()));
    }

    public function testAReachedDailyCeilingStopsTheCallBeforeItLeaves(): void
    {
        $gateway = $this->gateway(static fn () => self::answer('ok', new TokenUsage(promptTokens: 3_000_000, completionTokens: 0)), daily: 3.0);

        $gateway->ask(TestPurpose::Sorting, 'Premier appel, qui atteint le plafond');

        try {
            $gateway->ask(TestPurpose::Sorting, 'Second appel');
            self::fail('Le plafond doit refuser l\'appel.');
        } catch (CeilingReached) {
        }

        self::assertCount(1, $this->client->getCalls());
        self::assertSame(Outcome::Refused, $this->log->last()?->outcome);
        self::assertSame(0, $this->log->last()->costMicros);
    }

    public function testACeilingMayBeExceededByTheCostOfCallsAlreadyUnderway(): void
    {
        $gateway = $this->gateway(static fn ($model, $payload, array $options) => true === ($options['stream'] ?? false)
            ? new StreamResult((static function () {
                yield new TextDelta('ok');
                yield new TokenUsage(promptTokens: 3_000_000, completionTokens: 0);
            })())
            : self::answer('ok', new TokenUsage(promptTokens: 3_000_000, completionTokens: 0)), daily: 3.0);

        // Un appel part ; tant qu'il n'est pas revenu, son coût n'est pas connu.
        $underway = $gateway->stream(TestPurpose::Sorting, 'Premier appel, en cours');
        $gateway->ask(TestPurpose::Sorting, 'Second appel, parti avant le retour du premier');
        foreach ($underway->getContent() as $delta) {
        }

        self::assertCount(2, $this->client->getCalls(), 'les deux sont partis : le plafond est dépassé de leur coût');
        self::assertSame(6_000_000, array_sum(array_map(static fn ($record): int => $record->costMicros, $this->log->records())));

        $this->expectException(CeilingReached::class);
        $gateway->ask(TestPurpose::Sorting, 'Un troisième, une fois les deux revenus');
    }

    public function testThePurposeCeilingOnlyStopsItsOwnPurpose(): void
    {
        $gateway = $this->gateway(
            static fn () => self::answer('ok', new TokenUsage(promptTokens: 1_000_000, completionTokens: 0)),
            perPurpose: ['sorting' => 1.0],
        );

        $gateway->ask(TestPurpose::Sorting, 'Atteint le plafond du tri');
        $gateway->ask(TestPurpose::Chat, 'Une discussion part encore');

        $this->expectException(CeilingReached::class);
        $gateway->ask(TestPurpose::Sorting, 'Le tri, non');
    }

    public function testAPersonIsBrakedAfterHerHourlyCallsAndOnlySheAndOnlyForAnHour(): void
    {
        $this->client = new MockModelClient(static fn () => self::answer('ok', null));
        $gateway = $this->build($this->platform($this->client), $this->log, null, [], personHourly: 2);
        $anne = new CallContext(account: 'anne');

        $gateway->ask(TestPurpose::Sorting, 'Un', context: $anne);
        $gateway->ask(TestPurpose::Sorting, 'Deux', context: $anne);
        $refused = self::failureOf(static fn () => $gateway->ask(TestPurpose::Sorting, 'Trois', context: $anne));
        self::failureOf(static fn () => $gateway->ask(TestPurpose::Sorting, 'Quatre', context: $anne));
        $gateway->ask(TestPurpose::Sorting, 'Une autre personne', context: new CallContext(account: 'paul'));
        $gateway->ask(TestPurpose::Sorting, 'Un travail sans personne');
        $this->clock->modify('+61 minutes');
        $gateway->ask(TestPurpose::Sorting, 'Une heure après', context: $anne);

        self::assertInstanceOf(CeilingReached::class, $refused);
        self::assertStringContainsString('2 demandes', $refused->getMessage());
        self::assertCount(5, $this->client->getCalls(), 'les refus ne comptent pas dans le frein, et ne le prolongent pas');
    }

    public function testTheDailyCeilingStartsAgainTheNextDay(): void
    {
        $gateway = $this->gateway(static fn () => self::answer('ok', new TokenUsage(promptTokens: 3_000_000, completionTokens: 0)), daily: 3.0);

        $gateway->ask(TestPurpose::Sorting, 'Atteint le plafond');
        $this->clock->modify('+1 day');
        $gateway->ask(TestPurpose::Sorting, 'Le lendemain');

        self::assertCount(2, $this->client->getCalls());
    }

    public function testAStreamReadToTheEndIsWrittenOnceAsAnswered(): void
    {
        $gateway = $this->gateway(static fn () => new StreamResult((static function () {
            yield new TextDelta('Bon');
            yield new TextDelta('jour');
            yield new TokenUsage(promptTokens: 1000, completionTokens: 200);
        })()));

        $stream = $gateway->stream(TestPurpose::Sorting, 'Bonjour');
        $text = '';
        foreach ($stream->getContent() as $delta) {
            $text .= $delta instanceof TextDelta ? (string) $delta : '';
        }
        unset($stream);

        self::assertSame('Bonjour', $text);
        $record = $this->onlyRecord();
        self::assertSame(Outcome::Answered, $record->outcome);
        self::assertSame(3000, $record->costMicros);
    }

    public function testAStreamNobodyReadsToTheEndIsStillWritten(): void
    {
        $gateway = $this->gateway(static fn () => new StreamResult((static function () {
            yield new TokenUsage(promptTokens: 1000, completionTokens: 200);
            yield new TextDelta('Bon');
            yield new TextDelta('jour');
        })()));

        $stream = $gateway->stream(TestPurpose::Sorting, 'Bonjour');
        foreach ($stream->getContent() as $delta) {
            break;
        }
        unset($stream, $delta);
        gc_collect_cycles();

        $record = $this->onlyRecord();
        self::assertSame(Outcome::Interrupted, $record->outcome);
        self::assertSame(3000, $record->costMicros);
    }

    public function testAStreamReadToTheEndKeepsItsUsage(): void
    {
        $gateway = $this->gateway(static fn () => new StreamResult((static function () {
            yield new TextDelta('Bonjour');
            yield new TokenUsage(promptTokens: 1000, completionTokens: 200);
        })()));

        $stream = $gateway->stream(TestPurpose::Sorting, 'Bonjour');
        foreach ($stream->getContent() as $delta) {
        }

        $usage = $stream->getMetadata()->get('token_usage');
        self::assertInstanceOf(TokenUsage::class, $usage);
        self::assertSame(1000, $usage->getPromptTokens());
    }

    public function testEveryInstructionLeavesFollowedByTheSafeguards(): void
    {
        $gateway = $this->gateway(static fn () => self::answer('ok', null));

        $gateway->ask(TestPurpose::Chat, new MessageBag(Message::forSystem('Tu tries des notes.'), Message::ofUser('Bonjour')));
        $gateway->ask(TestPurpose::Chat, new MessageBag(Message::ofUser('Sans consigne')));
        $gateway->ask(TestPurpose::Chat, new MessageBag(Message::forSystem(Safeguards::onto('Déjà protégée')), Message::ofUser('Bonjour')));

        [$first, $second, $third] = array_map(static fn (array $call): string => json_encode($call['payload'], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE), $this->client->getCalls());
        self::assertStringContainsString('Tu tries des notes.\n\nProtections.', $first);
        self::assertStringContainsString('Protections.', $second);
        self::assertSame(1, substr_count($third, 'Protections.'));
    }

    public function testEveryImageLeavesWithoutItsHiddenInformation(): void
    {
        $gateway = $this->gateway(static fn () => self::answer('ok', null));
        $chunk = static fn (string $type, string $data): string => pack('N', \strlen($data)).$type.$data.pack('N', crc32($type.$data));
        $png = "\x89PNG\r\n\x1A\n".$chunk('IHDR', pack('NN', 1, 1)."\x08\x02\x00\x00\x00").$chunk('tEXt', "GPS\x0049.6 1.4").$chunk('IEND', '');

        $gateway->ask(TestPurpose::Chat, new MessageBag(Message::ofUser('Que vois-tu ?', new Image($png, 'image/png'))));

        $sent = json_encode($this->client->getCalls()[0]['payload'], \JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString(base64_encode($png), $sent);
        self::assertStringContainsString(base64_encode((string) ImageMetadata::strip($png, 'image/png')), $sent);
    }

    public function testAnImageThatCannotBeCleanedDoesNotLeave(): void
    {
        $gateway = $this->gateway(static fn () => self::answer('ok', null));

        self::assertInstanceOf(UncleanableImage::class, self::failureOf(static fn () => $gateway->ask(TestPurpose::Chat, new MessageBag(Message::ofUser('Et celle-ci ?', new Image('GIF89a', 'image/gif'))))));
        self::assertCount(0, $this->client->getCalls());
        self::assertSame(0, $this->onlyRecord()->costMicros);
    }

    public function testAnInputWithoutInstructionLeavesAsItIs(): void
    {
        $gateway = $this->gateway(static fn () => self::answer('ok', null));

        $gateway->ask(TestPurpose::Chat, 'Un texte à lire à voix haute');

        self::assertStringNotContainsString('Protections.', json_encode($this->client->getCalls()[0]['payload'], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE));
    }

    public function testNoCallLeavesBeforeSettingsAreSaved(): void
    {
        $this->client = new MockModelClient(static fn () => self::answer('ok', null));
        $gateway = new Gateway(
            new InMemorySettingsStore(),
            new ServiceLocator(['mock' => fn (): PlatformInterface => $this->platform($this->client)]),
            new Ceilings($this->log, $this->clock),
            $this->log,
            $this->clock,
        );

        self::assertInstanceOf(NoSettings::class, self::failureOf(static fn () => $gateway->ask(TestPurpose::Sorting, 'Bonjour')));
        self::assertCount(0, $this->client->getCalls());
        self::assertSame([], $this->log->records());
    }

    public function testAnAnswerIsNotLostWhenTheLogCannotBeWritten(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $levels = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->levels[] = (string) $level;
            }
        };
        $this->client = new MockModelClient(static fn () => self::answer('Bonjour', null));
        $gateway = $this->build($this->platform($this->client), new FailingCallLog(), null, [], $logger);

        self::assertSame('Bonjour', $gateway->ask(TestPurpose::Sorting, 'Bonjour')->getContent());
        self::assertSame(['critical'], $logger->levels);
    }

    public function testAModelThatCannotSearchTheWebAnswersWithoutSearchingAndTheLogSaysSo(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $messages = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->messages[] = (string) $message;
            }
        };
        $this->client = new MockModelClient(static fn () => self::answer('Sans chercher', null));
        $gateway = $this->build($this->platform($this->client), $this->log, null, [], $logger, 'openai-test');

        self::assertSame('Sans chercher', $gateway->ask(TestPurpose::Research, 'Cherche', capabilities: [Capability::WebSearch])->getContent());
        self::assertArrayNotHasKey('server_tools', $this->client->getCalls()[0]['options'] ?? []);
        self::assertStringContainsString('ne sait pas chercher sur internet', implode("\n", $logger->messages));
    }

    public function testAFeatureSwitchedOffNeverReachesTheModelEvenWhenTheApplicationAsksForIt(): void
    {
        $choices = new InMemoryFeatureChoices();
        $choices->choose(new FeatureChoice('anne', Feature::WebSearch, false, $this->clock->now()));
        $search = fn (string $mode, ?string $account): bool => (function () use ($mode, $account, $choices): bool {
            $this->client = new MockModelClient(static fn () => self::answer('Réponse', null));
            $gateway = $this->build($this->platform($this->client), $this->log, null, [], features: ['web_search' => $mode], choices: $choices);
            $gateway->ask(TestPurpose::Research, 'Cherche', context: new CallContext(account: $account), capabilities: [Capability::WebSearch]);

            return \array_key_exists('server_tools', $this->client->getCalls()[0]['options'] ?? []) || \array_key_exists('tools', $this->client->getCalls()[0]['options'] ?? []);
        })();

        self::assertTrue($search('on', 'anne'), 'toujours activée : la recherche part');
        self::assertFalse($search('off', 'paul'), 'désactivée : pour personne');
        self::assertFalse($search('choice', 'anne'), 'au choix : coupée par son interrupteur');
        self::assertTrue($search('choice', 'paul'), 'au choix : gardée par qui ne l\'a pas coupée');
    }

    public function testAPaceChosenForAThreadAnswersWithTheModelOfItsRoleInsteadOfThePurposeOne(): void
    {
        $this->client = new MockModelClient(static fn (Model $model) => self::answer($model->getName(), null));
        $gateway = $this->build($this->platform($this->client), $this->log, null, [], paces: [
            'rapide' => ['label' => 'Rapide', 'role' => 'light'],
            'precise' => ['label' => 'Précise', 'role' => 'strong'],
        ]);

        $gateway->ask(TestPurpose::Research, 'Cherche', context: new CallContext(pace: 'rapide'));
        $gateway->ask(TestPurpose::Research, 'Cherche', context: new CallContext(pace: 'inconnue'));
        $gateway->ask(TestPurpose::Research, 'Cherche');

        self::assertSame(['gemini-test', 'claude-test', 'claude-test'], array_map(static fn (array $call): string => $call['model']->getName(), $this->client->getCalls()));
        self::assertSame([Role::Light, Role::Strong, Role::Strong], array_map(static fn (CallRecord $record): Role => $record->role, $this->log->records()), 'le journal dit le rôle qui a vraiment répondu');
    }

    /**
     * @param array<string, float> $perPurpose
     */
    private function gateway(\Closure $responses, ?float $daily = null, array $perPurpose = []): Gateway
    {
        $this->client = new MockModelClient($responses);

        return $this->build($this->platform($this->client), $this->log, $daily, $perPurpose);
    }

    private function gatewayOn(PlatformInterface $platform): Gateway
    {
        return $this->build($platform, $this->log, null, []);
    }

    /**
     * @param array<string, float>                              $perPurpose
     * @param array<string, string>                             $features
     * @param array<string, array{label: string, role: string}> $paces
     */
    private function build(PlatformInterface $platform, CallLog $log, ?float $daily, array $perPurpose, ?AbstractLogger $logger = null, string $strong = 'claude-test', array $features = [], ?InMemoryFeatureChoices $choices = null, array $paces = [], ?int $personHourly = null): Gateway
    {
        $usd = static fn (string $since, float $input, float $output): array => ['since' => $since, 'currency' => 'USD', 'input' => $input, 'cache_read' => $input / 10, 'output' => $output];

        $store = new InMemorySettingsStore();
        $store->add(new SettingsVersion('v1', $this->clock->now(), 'test', null, SettingsSchema::normalize([
            'currency' => 'USD',
            'exchange_rates' => ['EUR' => 1.1],
            'zones' => ['default' => 'any'],
            'roles' => [
                'light' => ['model' => 'gemini-test', 'thinking' => 'low'],
                'standard' => ['model' => 'gemini-eu-test'],
                'strong' => ['model' => $strong, 'thinking' => 'high'],
            ],
            'models' => [
                'gemini-test' => ['platform' => 'mock', 'family' => 'gemini', 'region' => 'global', 'prices' => [$usd('2026-01-01', 1.0, 10.0), $usd('2027-06-01', 2.0, 20.0)]],
                'gemini-eu-test' => ['platform' => 'mock', 'family' => 'gemini', 'region' => 'eu', 'prices' => [['since' => '2026-01-01', 'currency' => 'EUR', 'input' => 2.0, 'output' => 4.0]]],
                'claude-test' => ['platform' => 'mock', 'family' => 'claude', 'prices' => [$usd('2026-01-01', 3.0, 15.0)]],
                'openai-test' => ['platform' => 'mock', 'family' => 'openai', 'prices' => [$usd('2026-01-01', 1.0, 4.0)]],
            ],
            'ceilings' => ['daily' => $daily, 'purposes' => $perPurpose, 'person_hourly' => $personHourly],
            'features' => $features,
            'paces' => $paces,
        ])));

        return new Gateway(
            $store,
            new ServiceLocator(['mock' => static fn (): PlatformInterface => $platform]),
            new Ceilings($log, $this->clock),
            $log,
            $this->clock,
            $logger ?? new NullLogger(),
            features: new Features($store, $choices ?? new InMemoryFeatureChoices()),
        );
    }

    private function platform(MockModelClient $client, ?\Symfony\AI\Platform\ResultConverterInterface $converter = null): PlatformInterface
    {
        return new Platform(
            [new Provider('mock', [$client], [$converter ?? new MockResultConverter()], new FallbackModelCatalog())],
            new CatalogBasedModelRouter(),
        );
    }

    private static function answer(string $text, ?TokenUsage $usage): ResultInterface
    {
        $result = new TextResult($text);

        if (null !== $usage) {
            $result->getMetadata()->add('token_usage', $usage);
        }

        return $result;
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

    private function onlyRecord(): CallRecord
    {
        $records = $this->log->records();
        self::assertCount(1, $records);

        return $records[0];
    }
}
