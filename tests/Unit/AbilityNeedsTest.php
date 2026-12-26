<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit;

use ArnaudMoncondhuy\Synapse\Bridge\Http\LiveAnswer;
use ArnaudMoncondhuy\Synapse\CallContext;
use ArnaudMoncondhuy\Synapse\CallRecord;
use ArnaudMoncondhuy\Synapse\Editing\KnownModel;
use ArnaudMoncondhuy\Synapse\Editing\KnownModels;
use ArnaudMoncondhuy\Synapse\Editing\SettingsFaults;
use ArnaudMoncondhuy\Synapse\Editing\SettingsSchema;
use ArnaudMoncondhuy\Synapse\Gateway\Ceilings;
use ArnaudMoncondhuy\Synapse\Gateway\Gateway;
use ArnaudMoncondhuy\Synapse\NeedsAbilities;
use ArnaudMoncondhuy\Synapse\NoAbleModel;
use ArnaudMoncondhuy\Synapse\SettingsVersion;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryCallLog;
use ArnaudMoncondhuy\Synapse\Testing\InMemorySettingsStore;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\AbleTestPurpose;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\TestPurpose;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\UnknownNeedPurpose;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\AI\Platform\Message\Content\Audio;
use Symfony\AI\Platform\Message\Content\ContentInterface;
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
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\Test\MockModelClient;
use Symfony\AI\Platform\Test\MockResultConverter;
use Symfony\AI\Platform\TokenUsage\TokenUsage;
use Symfony\AI\Platform\Tool\ExecutionReference;
use Symfony\AI\Platform\Tool\Tool;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;

/**
 * Ce dont une tâche a besoin, que la porte garantit d'après le catalogue des modèles.
 */
final class AbilityNeedsTest extends TestCase
{
    private const array PRICE = [['since' => '2026-01-01', 'currency' => 'USD', 'input' => 1.0, 'output' => 10.0]];

    private MockClock $clock;

    private InMemoryCallLog $log;

    /** @var list<string> les modèles appelés, dans l'ordre */
    private array $asked = [];

    /** @var list<string> */
    private array $warnings = [];

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-12-19 10:00:00');
        $this->log = new InMemoryCallLog();
    }

    public function testTheWordsOfANeedAreThoseOfTheCatalogue(): void
    {
        $constants = array_values(array_filter(new \ReflectionClass(NeedsAbilities::class)->getConstants(), \is_string(...)));

        self::assertSame(array_keys(KnownModel::ABILITIES), $constants);
    }

    public function testATaskWhoseModelCannotDoWhatItNeedsIsServedByTheFirstFallbackThatCan(): void
    {
        $gateway = $this->gateway(['standard' => ['model' => 'claude-haiku-4-5', 'fallbacks' => ['claude-sonnet-4-6', 'gemini-3.5-flash-lite']]]);

        $result = $gateway->ask(AbleTestPurpose::Listen, 'Écoute ce vocal');

        self::assertSame('réponse de gemini-3.5-flash-lite', $result->getContent());
        self::assertSame(['gemini-3.5-flash-lite'], $this->asked, 'les modèles qui n\'écoutent pas l\'audio ne sont pas essayés');
        self::assertSame(['gemini-3.5-flash-lite'], array_map(static fn (CallRecord $record): string => $record->model, $this->log->records()), 'le journal dit quel modèle a répondu');
        self::assertCount(1, $this->warnings);
        self::assertStringContainsString('claude-haiku-4-5', $this->warnings[0]);
        self::assertStringContainsString('écoute l\'audio', $this->warnings[0]);
    }

    public function testWithoutAFallbackThatCanTheFirstModelOfTheSettingsThatCanAndProducesTheSameThingAnswers(): void
    {
        $gateway = $this->gateway(['light' => ['model' => 'claude-haiku-4-5', 'thinking' => 'low']], [
            'gemini-3.1-flash-image' => ['platform' => 'mock', 'family' => 'gemini', 'region' => 'eu', 'prices' => self::PRICE],
            'gemini-3.6-flash' => ['platform' => 'mock', 'family' => 'gemini', 'region' => 'eu', 'retires' => '2026-12-01', 'prices' => self::PRICE],
            'gemini-4-neon' => ['platform' => 'mock', 'family' => 'gemini', 'region' => 'global', 'prices' => self::PRICE],
            'gemini-4-hydrogen' => ['platform' => 'mock', 'family' => 'gemini', 'region' => 'eu', 'prices' => self::PRICE],
        ]);

        $gateway->ask(AbleTestPurpose::Watch, 'Regarde cette vidéo');

        self::assertSame(['gemini-4-hydrogen'], $this->asked, 'ni le modèle qui dessine, ni le modèle retiré, ni celui servi hors d\'Europe');
    }

    public function testAModelTheCatalogueDoesNotKnowIsTrustedToDoWhatTheTaskNeeds(): void
    {
        $gateway = $this->gateway(['standard' => ['model' => 'maison-7b', 'fallbacks' => ['gemini-3.5-flash-lite']]]);

        $gateway->ask(AbleTestPurpose::Listen, 'Écoute ce vocal');

        self::assertSame(['maison-7b'], $this->asked);
        self::assertSame([], $this->warnings);
    }

    public function testATaskWithoutNeedsAndAnApplicationThatSaysNoneAreServedAsBefore(): void
    {
        $gateway = $this->gateway(['light' => ['model' => 'claude-haiku-4-5'], 'standard' => ['model' => 'claude-haiku-4-5']]);

        $gateway->ask(AbleTestPurpose::Plain, 'Trie cette note');
        $gateway->ask(TestPurpose::Chat, 'Bonjour');

        self::assertSame(['claude-haiku-4-5', 'claude-haiku-4-5'], $this->asked);
    }

    public function testWhenNoModelOfTheSettingsCanDoWhatTheTaskNeedsTheCallDoesNotLeave(): void
    {
        $gateway = $this->gateway(['standard' => ['model' => 'claude-haiku-4-5', 'fallbacks' => ['claude-sonnet-4-6']]]);

        $failure = self::failureOf(static fn () => $gateway->ask(AbleTestPurpose::Listen, 'Écoute ce vocal'));

        self::assertInstanceOf(NoAbleModel::class, $failure);
        self::assertSame(['écoute l\'audio'], $failure->needs);
        self::assertStringContainsString('« listen »', $failure->getMessage());
        self::assertStringContainsString('« Modèles »', $failure->getMessage());
        self::assertSame([], $this->asked);
        self::assertSame([], $this->log->records(), 'un appel qui ne part pas ne s\'écrit pas au journal');
    }

    public function testWhatACallCarriesOnlyGoesToAModelTheCatalogueSaysCanTakeIt(): void
    {
        $gateway = $this->gateway(['standard' => ['model' => 'gpt-oss-120b', 'fallbacks' => ['Qwen2.5-VL-72B-Instruct', 'claude-haiku-4-5', 'gemini-3.5-flash-lite']]]);
        $tool = new Tool(new ExecutionReference('X'), 'list_services', 'Les services.');
        $carrying = static fn (ContentInterface $file): MessageBag => new MessageBag(Message::ofUser('Regarde', $file));

        $gateway->ask(TestPurpose::Chat, 'Bonjour');
        $gateway->ask(TestPurpose::Chat, $carrying(new Image('GIF89a', 'image/gif')));
        $gateway->ask(TestPurpose::Chat, $carrying(new Image('GIF89a', 'image/gif')), ['tools' => [$tool]]);
        $gateway->ask(TestPurpose::Chat, $carrying(new Audio('son', 'audio/mpeg')));

        self::assertSame(['gpt-oss-120b', 'Qwen2.5-VL-72B-Instruct', 'claude-haiku-4-5', 'gemini-3.5-flash-lite'], $this->asked);
    }

    public function testAPhotoNoModelOfTheSettingsCanReadIsToldToThePersonAndDoesNotLeave(): void
    {
        $gateway = $this->gateway(['standard' => ['model' => 'gpt-oss-120b']]);

        $failure = self::failureOf(static fn () => $gateway->ask(TestPurpose::Chat, new MessageBag(Message::ofUser('Regarde', new Image('GIF89a', 'image/gif')))));

        self::assertInstanceOf(NoAbleModel::class, $failure);
        self::assertSame([], $this->asked);
        self::assertSame('Aucun modèle réglé ici ne peut traiter ce message : il en faudrait un qui lit les images.', LiveAnswer::sentence($failure));
    }

    public function testAnEarlierPhotoNoModelCanReadDoesNotStopTheRestOfTheThread(): void
    {
        $gateway = $this->gateway(['standard' => ['model' => 'gpt-oss-120b']]);

        $result = $gateway->ask(TestPurpose::Chat, new MessageBag(Message::ofUser('Regarde', new Image('GIF89a', 'image/gif')), Message::ofUser('Bonjour')));

        self::assertSame('réponse de gpt-oss-120b', $result->getContent());
    }

    public function testAForcedModelThatCannotDoWhatTheTaskNeedsIsRefusedNotReplaced(): void
    {
        $gateway = $this->gateway(['standard' => ['model' => 'gemini-3.5-flash-lite']], [
            'claude-haiku-4-5' => ['platform' => 'mock', 'family' => 'claude', 'region' => 'eu', 'prices' => self::PRICE],
        ]);

        $failure = self::failureOf(static fn () => $gateway->ask(AbleTestPurpose::Listen, 'Écoute ce vocal', context: new CallContext(model: 'claude-haiku-4-5')));

        self::assertInstanceOf(NoAbleModel::class, $failure);
        self::assertStringContainsString('« claude-haiku-4-5 »', $failure->getMessage());
        self::assertSame([], $this->asked);

        $gateway->ask(AbleTestPurpose::Listen, 'Écoute ce vocal', context: new CallContext(model: 'gemini-3.5-flash-lite'));

        self::assertSame(['gemini-3.5-flash-lite'], $this->asked, 'un modèle forcé qui sait répond');
    }

    public function testATaskThatNeedsAnAbilityTheCatalogueDoesNotKnowStopsTheApplicationFromStarting(): void
    {
        self::assertSame([], SettingsFaults::ofPurposes(AbleTestPurpose::class));

        $faults = SettingsFaults::ofPurposes(UnknownNeedPurpose::class);

        self::assertCount(1, $faults);
        self::assertStringContainsString('« odorat »', $faults[0]);
    }

    public function testTheCatalogueTrustsATextModelWhoseAbilitiesItDoesNotKnowButNeverAModelThatSpeaksOrMakesEmbeddings(): void
    {
        self::assertTrue(KnownModels::mayDo('gemini-3.5-flash-lite', ['audio', 'video']));
        self::assertFalse(KnownModels::mayDo('claude-haiku-4-5', ['audio']));
        self::assertTrue(KnownModels::mayDo('maison-7b', ['pdf']), 'il est absent du catalogue');
        self::assertFalse(KnownModels::mayDo('gemini-3.8-flash-tts', ['audio']), 'un modèle qui parle ne lit rien de ce qu\'une tâche demande');
        self::assertFalse(KnownModels::mayDo('gemini-embedding-2', ['tools']), 'un modèle d\'empreintes non plus');
        self::assertTrue(KnownModels::mayDo('gemini-embedding-2', []), 'mais il sert une tâche sans besoin');
        self::assertSame(KnownModel::EMBEDDING, KnownModels::find('gemini-embedding-2')?->kind);
        self::assertSame(KnownModel::VOICE, KnownModels::find('gemini-3.8-flash-tts')?->kind);
    }

    /**
     * @param array<string, array<string, mixed>> $roles  par rôle ; les autres prennent le modèle du rôle léger
     * @param array<string, array<string, mixed>> $others des modèles des réglages qu'aucun rôle ne nomme
     */
    private function gateway(array $roles, array $others = []): Gateway
    {
        $roles += ['light' => $roles['standard'] ?? ['model' => 'claude-haiku-4-5']];
        $roles += ['standard' => $roles['light'], 'strong' => $roles['light']];
        $models = [];

        foreach ($roles as $role) {
            foreach ([$role['model'], ...$role['fallbacks'] ?? []] as $name) {
                $models[$name] = ['platform' => 'mock', 'family' => str_starts_with((string) $name, 'claude') ? 'claude' : 'gemini', 'region' => 'eu', 'prices' => self::PRICE];
            }
        }

        $store = new InMemorySettingsStore();
        $store->add(new SettingsVersion('v1', $this->clock->now(), 'test', null, SettingsSchema::normalize([
            'roles' => $roles,
            'models' => $models + $others,
        ])));

        $client = new MockModelClient(function (Model $model): ResultInterface {
            $this->asked[] = $model->getName();
            $result = new TextResult('réponse de '.$model->getName());
            $result->getMetadata()->add('token_usage', new TokenUsage(promptTokens: 100, completionTokens: 10));

            return $result;
        });
        $platform = new Platform([new Provider('mock', [$client], [new MockResultConverter()], new FallbackModelCatalog())], new CatalogBasedModelRouter());

        $logger = new class($this->warnings) extends AbstractLogger {
            /** @param list<string> $warnings */
            public function __construct(private array &$warnings)
            {
            }

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->warnings[] = strtr((string) $message, array_combine(
                    array_map(static fn (string $key): string => '{'.$key.'}', array_keys($context)),
                    array_map(static fn (mixed $value): string => \is_scalar($value) ? (string) $value : '', $context),
                ));
            }
        };

        return new Gateway(
            $store,
            new ServiceLocator(['mock' => static fn (): PlatformInterface => $platform]),
            new Ceilings($this->log, $this->clock),
            $this->log,
            $this->clock,
            $logger,
        );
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
