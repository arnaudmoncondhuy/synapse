<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit\Agent;

use ArnaudMoncondhuy\Synapse\ActsForAccount;
use ArnaudMoncondhuy\Synapse\Agent\Assistant;
use ArnaudMoncondhuy\Synapse\Agent\RunScope;
use ArnaudMoncondhuy\Synapse\Agent\Wake\Waker;
use ArnaudMoncondhuy\Synapse\Bridge\Security\PermissionToolAccess;
use ArnaudMoncondhuy\Synapse\Editing\SettingsSchema;
use ArnaudMoncondhuy\Synapse\Feature;
use ArnaudMoncondhuy\Synapse\FeatureChoice;
use ArnaudMoncondhuy\Synapse\Features;
use ArnaudMoncondhuy\Synapse\Gateway\Ceilings;
use ArnaudMoncondhuy\Synapse\Gateway\Gateway;
use ArnaudMoncondhuy\Synapse\Initiative;
use ArnaudMoncondhuy\Synapse\InitiativeOutcome;
use ArnaudMoncondhuy\Synapse\SettingsVersion;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryCallLog;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryFeatureChoices;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryInitiatives;
use ArnaudMoncondhuy\Synapse\Testing\InMemorySettingsStore;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\TestWake;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Toolbox\Toolbox;
use Symfony\AI\Platform\ModelCatalog\FallbackModelCatalog;
use Symfony\AI\Platform\ModelRouter\CatalogBasedModelRouter;
use Symfony\AI\Platform\Platform;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Provider;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\Test\MockModelClient;
use Symfony\AI\Platform\Test\MockResultConverter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;

/**
 * Les réveils : quand ils passent, ce qu'ils disent ou taisent, et ce que le journal en garde.
 */
final class WakerTest extends TestCase
{
    private MockModelClient $client;

    private MockClock $clock;

    private InMemoryInitiatives $journal;

    private InMemorySettingsStore $settings;

    private InMemoryFeatureChoices $choices;

    private InMemoryCallLog $log;

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-12-18 07:30:00');
        $this->journal = new InMemoryInitiatives();
        $this->choices = new InMemoryFeatureChoices();
        $this->log = new InMemoryCallLog();
        $this->settings = new InMemorySettingsStore();
    }

    public function testAWakeWritesToThePersonOnlyWhenSomethingDeservesItAndSaysWhyItKeptSilent(): void
    {
        $wake = new TestWake();
        $waker = $this->waker($wake, [new TextResult('Le dossier 14 attend la relance du client.'), new TextResult('[Rien] tout est à jour.')]);

        $passes = $waker->run();

        self::assertSame([InitiativeOutcome::Spoke, InitiativeOutcome::Silent], array_map(static fn (Initiative $pass): InitiativeOutcome => $pass->outcome, $passes));
        self::assertSame(['anne' => 'Le dossier 14 attend la relance du client.'], $wake->delivered);
        self::assertSame('tout est à jour', $passes[1]->reason);
        self::assertNull($passes[1]->said);
        self::assertCount(1, $this->journal->of('bruno'), 'un passage silencieux s\'inscrit aussi');
        self::assertStringContainsString(Waker::RULE, json_encode($this->client->getCalls()[0], \JSON_UNESCAPED_UNICODE) ?: '');
    }

    public function testAWakeWithNothingToLookAtCallsNoModelAndIsStillJournaled(): void
    {
        $waker = $this->waker(new TestWake(['anne'], ['anne' => null]), []);

        $passes = $waker->run();

        self::assertSame(InitiativeOutcome::Nothing, $passes[0]->outcome);
        self::assertSame([], $this->client->getCalls());
        self::assertCount(1, $this->journal->of('anne'));
    }

    public function testAWakePassesForEachPersonOnlyWhenItIsItsTimeUnlessForced(): void
    {
        $waker = $this->waker(new TestWake(['anne']), static fn (): ResultInterface => new TextResult('[rien]'));

        self::assertCount(1, $waker->run());
        $this->clock->modify('+30 minutes');
        self::assertSame([], $waker->run(), 'son heure n\'est pas revenue');
        self::assertCount(1, $waker->run(force: true));
        $this->clock->modify('+61 minutes');
        self::assertCount(1, $waker->run(null), 'une heure plus tard, il repasse');
        self::assertSame([], $waker->run('autre'), 'seul le réveil nommé passe');
    }

    public function testAWakeSwitchedOffByThePersonNeverPassesForHer(): void
    {
        $this->settings->add(new SettingsVersion('v2', $this->clock->now(), 'test', null, self::document(['features' => ['wakes' => 'choice']])));
        $this->choices->choose(new FeatureChoice('anne', Feature::Wakes, false, $this->clock->now()));
        $waker = $this->waker(new TestWake(), static fn (): ResultInterface => new TextResult('[rien]'), false);

        $passes = $waker->run();

        self::assertSame(['bruno'], array_map(static fn (Initiative $pass): string => $pass->account, $passes));
        self::assertSame([], $this->journal->of('anne'));
    }

    public function testADeliveryThatFailsIsJournaledWithoutStoppingTheOtherPersons(): void
    {
        $wake = new TestWake(refusing: ['anne']);
        $waker = $this->waker($wake, static fn (): ResultInterface => new TextResult('Le dossier 14 attend.'));

        $passes = $waker->run();

        self::assertSame([InitiativeOutcome::Failed, InitiativeOutcome::Spoke], array_map(static fn (Initiative $pass): InitiativeOutcome => $pass->outcome, $passes));
        self::assertSame('ce qu\'il avait à dire n\'a pas pu être remis', $passes[0]->reason);
        self::assertNull($passes[0]->said, 'ce qui n\'a pas été remis ne passe pas pour dit');
        self::assertSame(['bruno' => 'Le dossier 14 attend.'], $wake->delivered);
    }

    public function testEachPassOfAWakeRunsInTheContextOfItsAccount(): void
    {
        $acting = new class implements ActsForAccount {
            /** @var list<string> */
            public array $accounts = [];

            public function run(string $account, callable $work): mixed
            {
                $this->accounts[] = $account;

                return $work();
            }
        };
        $waker = $this->waker(new TestWake(), static fn (): ResultInterface => new TextResult('[rien]'), acting: $acting);

        $waker->run();

        self::assertSame(['anne', 'bruno'], $acting->accounts);
    }

    public function testAWakeStoppedByACeilingIsJournaledAsBraked(): void
    {
        $this->settings->add(new SettingsVersion('v2', $this->clock->now(), 'test', null, self::document(['ceilings' => ['daily' => 0.0]])));
        $waker = $this->waker(new TestWake(['anne']), static fn (): ResultInterface => new TextResult('Jamais dit.'), false);

        $passes = $waker->run();

        self::assertSame(InitiativeOutcome::Braked, $passes[0]->outcome);
        self::assertNotNull($passes[0]->reason);
    }

    /**
     * @param list<ResultInterface>|\Closure(): ResultInterface $script
     */
    private function waker(TestWake $wake, array|\Closure $script, bool $defaultSettings = true, ?ActsForAccount $acting = null): Waker
    {
        $queue = $script;
        $this->client = new MockModelClient(static function () use (&$queue): ResultInterface {
            $result = $queue instanceof \Closure ? $queue() : array_shift($queue);
            \assert($result instanceof ResultInterface);

            return $result;
        });
        $platform = new Platform([new Provider('mock', [$this->client], [new MockResultConverter()], new FallbackModelCatalog())], new CatalogBasedModelRouter());

        if ($defaultSettings) {
            $this->settings->add(new SettingsVersion('v1', $this->clock->now(), 'test', null, self::document()));
        }

        $gateway = new Gateway($this->settings, new ServiceLocator(['mock' => static fn (): PlatformInterface => $platform]), new Ceilings($this->log, $this->clock), $this->log, $this->clock);
        $assistant = new Assistant($gateway, new Toolbox([]), new PermissionToolAccess(), $this->settings, $this->log, new RunScope());

        return new Waker($assistant, $this->journal, $this->clock, [$wake], new Features($this->settings, $this->choices), acting: $acting);
    }

    /**
     * @param array<string, mixed> $more
     *
     * @return array<string, mixed>
     */
    private static function document(array $more = []): array
    {
        return SettingsSchema::normalize($more + [
            'zones' => ['default' => 'any'],
            'roles' => ['light' => ['model' => 'm'], 'standard' => ['model' => 'm'], 'strong' => ['model' => 'm']],
            'models' => ['m' => ['platform' => 'mock', 'family' => 'gemini', 'prices' => [['since' => '2026-01-01', 'currency' => 'USD', 'input' => 1.0, 'output' => 10.0]]]],
        ]);
    }
}
