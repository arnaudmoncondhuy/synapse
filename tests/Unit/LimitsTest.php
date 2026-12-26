<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit;

use ArnaudMoncondhuy\Synapse\ActingAccount;
use ArnaudMoncondhuy\Synapse\Agent\GuardedToolbox;
use ArnaudMoncondhuy\Synapse\Bridge\Security\PermissionToolAccess;
use ArnaudMoncondhuy\Synapse\CallContext;
use ArnaudMoncondhuy\Synapse\CeilingReached;
use ArnaudMoncondhuy\Synapse\Currency;
use ArnaudMoncondhuy\Synapse\Editing\MissingSettings;
use ArnaudMoncondhuy\Synapse\Editing\SettingsFaults;
use ArnaudMoncondhuy\Synapse\Editing\SettingsSchema;
use ArnaudMoncondhuy\Synapse\Gateway\CallSlots;
use ArnaudMoncondhuy\Synapse\Gateway\Ceilings;
use ArnaudMoncondhuy\Synapse\Gateway\Gateway;
use ArnaudMoncondhuy\Synapse\Gateway\GestureQuota;
use ArnaudMoncondhuy\Synapse\Gateway\OpenCall;
use ArnaudMoncondhuy\Synapse\Money;
use ArnaudMoncondhuy\Synapse\Outcome;
use ArnaudMoncondhuy\Synapse\SettingsVersion;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryCallLog;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryGestures;
use ArnaudMoncondhuy\Synapse\Testing\InMemorySettingsStore;
use ArnaudMoncondhuy\Synapse\Testing\TrialSettings;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\StagedTestPurpose;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\TestPurpose;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\Tool\LookUpTool;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Toolbox\Toolbox;
use Symfony\AI\Platform\Bridge\Anthropic\Factory as AnthropicFactory;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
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
use Symfony\AI\Platform\Test\MockModelClient;
use Symfony\AI\Platform\Test\MockResultConverter;
use Symfony\AI\Platform\TokenUsage\TokenUsage;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;

/**
 * Les limites que l'application déclare et que Synapse fait respecter : l'estimation d'un appel,
 * la réserve du plafond du jour, l'appel coupé, les gestes comptés et le compte pour lequel
 * l'application agit.
 */
final class LimitsTest extends TestCase
{
    private MockClock $clock;

    private InMemoryCallLog $log;

    private InMemorySettingsStore $store;

    private MockModelClient $client;

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-12-21 10:00:00');
        $this->log = new InMemoryCallLog();
        $this->store = new InMemorySettingsStore();
    }

    public function testAnEstimateCountsWithWhatIsSpentBeforeTheCallLeaves(): void
    {
        $gateway = $this->gateway(['daily' => 3.0]);
        $gateway->ask(TestPurpose::Sorting, 'Un');
        $gateway->ask(TestPurpose::Sorting, 'Deux');

        $refused = self::failureOf(static fn () => $gateway->ask(TestPurpose::Sorting, 'Trop cher', [Gateway::ESTIMATE => 1.5]));
        $gateway->ask(TestPurpose::Sorting, 'Assez petit', [Gateway::ESTIMATE => 0.5]);

        self::assertInstanceOf(CeilingReached::class, $refused);
        self::assertCount(3, $this->client->getCalls(), 'l\'appel trop cher n\'est pas parti');
        self::assertSame(Outcome::Refused, $this->log->records()[2]->outcome);
        self::assertArrayNotHasKey(Gateway::ESTIMATE, $this->client->getCalls()[2]['options'], 'l\'estimation ne part pas chez le fournisseur');
    }

    public function testATaskAsksWhetherItsCallWouldLeaveWithoutCallingNorWriting(): void
    {
        $gateway = $this->gateway(['daily' => 3.0, 'purposes' => ['chat' => 1.2]]);
        $gateway->ask(TestPurpose::Sorting, 'Un');
        $gateway->ask(TestPurpose::Chat, 'Deux');
        $ceilings = $this->ceilings();

        self::assertTrue($ceilings->affords(TestPurpose::Sorting, 0.5));
        self::assertFalse($ceilings->affords(TestPurpose::Sorting, 1.0));
        self::assertFalse($ceilings->affords(TestPurpose::Chat, 0.5), 'le plafond de l\'usage compte aussi');
        self::assertTrue($ceilings->affords(TestPurpose::Research), 'sans estimation, seul le déjà dépensé compte');
        self::assertCount(2, $this->log->records(), 'la question ne s\'écrit pas au journal');
    }

    public function testTheReserveOfTheDailyCeilingIsKeptForItsPurposesAndStages(): void
    {
        $gateway = $this->gateway(['daily' => 3.0, 'reserve' => ['amount' => 1.0, 'purposes' => ['chat']]]);
        $gateway->ask(TestPurpose::Sorting, 'Un');
        $gateway->ask(TestPurpose::Sorting, 'Deux');

        $refused = self::failureOf(static fn () => $gateway->ask(TestPurpose::Sorting, 'Hors de la réserve'));
        $gateway->ask(TestPurpose::Chat, 'Dans la réserve');

        self::assertInstanceOf(CeilingReached::class, $refused);
        self::assertStringContainsString('réserve', $refused->getMessage());
        self::assertCount(3, $this->client->getCalls());
        self::assertInstanceOf(CeilingReached::class, self::failureOf(static fn () => $gateway->ask(TestPurpose::Chat, 'Au-delà du plafond')), 'la réserve s\'arrête au plafond du jour');

        $settings = $this->settingsWith(['daily' => 3.0, 'reserve' => ['amount' => 1.0, 'stages' => ['wake' => ['thinking']]]]);
        self::assertTrue($settings->mayUseReserve(StagedTestPurpose::Wake, 'thinking'));
        self::assertFalse($settings->mayUseReserve(StagedTestPurpose::Wake, 'triage'));
        self::assertFalse($settings->mayUseReserve(StagedTestPurpose::Wake));
    }

    public function testAReserveMustFitUnderADailyCeilingAndNameWhatTheApplicationDeclares(): void
    {
        $faults = static fn (array $ceilings): array => SettingsFaults::of(self::document($ceilings), StagedTestPurpose::class, ['mock']);

        self::assertContains('La réserve ne sert que sous un plafond du jour : en fixer un, ou retirer la réserve.', $faults(['reserve' => ['amount' => 1.0]]));
        self::assertContains('La réserve (4) dépasse le plafond du jour (3).', $faults(['daily' => 3.0, 'reserve' => ['amount' => 4.0]]));
        self::assertContains('La réserve vise l\'usage « inconnu », que l\'application ne déclare pas.', $faults(['daily' => 3.0, 'reserve' => ['amount' => 1.0, 'purposes' => ['inconnu']]]));
        self::assertContains('La réserve vise l\'étage « soir » de l\'usage « wake », qu\'il ne déclare pas.', $faults(['daily' => 3.0, 'reserve' => ['amount' => 1.0, 'stages' => ['wake' => ['soir']]]]));
        self::assertSame([], $faults(['daily' => 3.0, 'reserve' => ['amount' => 1.0, 'purposes' => ['chat'], 'stages' => ['wake' => ['thinking']]]]));
    }

    public function testACallCutAfterItLeftIsWrittenAtItsEstimateSoTheCeilingSeesIt(): void
    {
        $gateway = $this->claudeGateway(static fn () => throw new TransportException('Idle timeout reached for "https://api.anthropic.com/v1/messages".'));

        self::failureOf(static fn () => $gateway->ask(TestPurpose::Sorting, new MessageBag(Message::ofUser('Bonjour')), [Gateway::ESTIMATE => 0.25]));
        self::failureOf(static fn () => $gateway->ask(TestPurpose::Sorting, new MessageBag(Message::ofUser('Bonjour'))));

        [$estimated, $longest] = $this->log->records();
        self::assertSame(Outcome::Interrupted, $estimated->outcome);
        self::assertSame(250_000, $estimated->referenceCostMicros, 'au prix annoncé');
        self::assertSame('unreachable', $estimated->error);
        self::assertSame(16_000 * 10, $longest->referenceCostMicros, 'sans estimation, au prix de tout ce qu\'il pouvait écrire');
        self::assertSame(410_000, $this->log->spentSince($this->clock->now()->setTime(0, 0), Currency::Usd)->micros);
    }

    public function testAFallbackDoesNotLeaveOnceACutCallHasReachedTheCeiling(): void
    {
        $sent = 0;
        $gateway = $this->claudeGateway(static function () use (&$sent): never {
            ++$sent;

            throw new TransportException('Idle timeout reached for "https://api.anthropic.com/v1/messages".');
        }, ['daily' => 0.4], ['secours']);

        $failure = self::failureOf(static fn () => $gateway->ask(TestPurpose::Sorting, new MessageBag(Message::ofUser('Bonjour')), [Gateway::ESTIMATE => 0.25]));

        self::assertInstanceOf(CeilingReached::class, $failure, 'le premier appel compte 0,25 : le second dépasserait 0,40');
        self::assertSame(1, $sent);
        self::assertSame([Outcome::Interrupted, Outcome::Refused], array_map(static fn ($call): Outcome => $call->outcome, $this->log->records()));
    }

    public function testACallThatCouldNotConnectSentNothingAndCostsNothing(): void
    {
        $gateway = $this->claudeGateway(static fn () => throw new TransportException('Could not resolve host: api.anthropic.com'));

        self::failureOf(static fn () => $gateway->ask(TestPurpose::Sorting, new MessageBag(Message::ofUser('Bonjour')), [Gateway::ESTIMATE => 0.25]));

        self::assertSame(Outcome::Failed, $this->log->records()[0]->outcome);
        self::assertSame(0, $this->log->records()[0]->referenceCostMicros);
    }

    public function testAGestureIsCountedPerPersonOverTheDayOrOverSlidingHours(): void
    {
        $this->settingsWith(['gestures' => ['check_note' => ['max' => 2], 'write_note' => ['max' => 1, 'hours' => 24]]]);
        $quota = $this->quota();

        self::assertTrue($quota->take('check_note', 'anne'));
        self::assertTrue($quota->take('check_note', 'anne'));
        self::assertFalse($quota->take('check_note', 'anne'));
        self::assertTrue($quota->allows('check_note', 'paul'), 'chaque personne a sa limite');
        self::assertSame(2, $quota->count('check_note', 'anne'));
        self::assertTrue($quota->take('write_note', 'anne'));
        self::assertTrue($quota->allows('sans_limite', 'anne'));
        $quota->record('sans_limite', 'anne');
        self::assertSame(0, $quota->count('sans_limite', 'anne'), 'un geste sans limite ne se compte pas');

        $this->clock->modify('+15 hours');
        self::assertTrue($quota->allows('check_note', 'anne'), 'un nouveau jour, à minuit');
        self::assertFalse($quota->allows('write_note', 'anne'), 'vingt-quatre heures glissantes');
        $this->clock->modify('+10 hours');
        self::assertTrue($quota->allows('write_note', 'anne'));
        self::assertSame([['gesture' => 'check_note', 'max' => 2, 'hours' => null, 'taken' => []], ['gesture' => 'write_note', 'max' => 1, 'hours' => 24, 'taken' => []]], $quota->overview());
    }

    public function testAnActionOfTheAssistantStopsAtItsLimitAndTheModelIsTold(): void
    {
        $this->settingsWith(['gestures' => ['look_up' => ['max' => 1]]]);
        $tool = new LookUpTool();
        $toolbox = new GuardedToolbox(new Toolbox([$tool]), new PermissionToolAccess(), context: new CallContext(account: 'anne'), quota: $this->quota());

        $first = $toolbox->execute(new ToolCall('1', 'look_up', ['name' => 'Paul']));
        $second = $toolbox->execute(new ToolCall('2', 'look_up', ['name' => 'Léa']));

        self::assertSame('Fiche de Paul', $first->getResult());
        self::assertSame(\sprintf(GuardedToolbox::GESTURE_LIMIT, 'look_up', 1, 'par jour'), $second->getResult());
        self::assertSame(['Paul'], $tool->asked);
    }

    public function testACallWithoutAccountTakesTheOneTheApplicationActsForAndAGivenOneWins(): void
    {
        $acting = new class implements ActingAccount {
            public function actingId(): string
            {
                return 'anne';
            }
        };
        $gateway = $this->gateway(['person_hourly' => 2], $acting);

        $gateway->ask(TestPurpose::Sorting, 'Un');
        $gateway->ask(TestPurpose::Sorting, 'Deux', context: new CallContext(account: 'paul'));
        $gateway->ask(TestPurpose::Sorting, 'Trois');
        $refused = self::failureOf(static fn () => $gateway->ask(TestPurpose::Sorting, 'Quatre'));

        self::assertSame(['anne', 'paul', 'anne', 'anne'], array_map(static fn ($record): ?string => $record->account, $this->log->records()));
        self::assertInstanceOf(CeilingReached::class, $refused, 'le frein d\'une personne joue sans que chaque appel la nomme');
    }

    public function testTheSpendingOfTodayReadsInAllForAPurposeAndForAPerson(): void
    {
        $gateway = $this->gateway([]);
        $gateway->ask(TestPurpose::Sorting, 'Un', context: new CallContext(account: 'anne'));
        $gateway->ask(TestPurpose::Chat, 'Deux', context: new CallContext(account: 'anne'));
        $gateway->ask(TestPurpose::Chat, 'Trois', context: new CallContext(account: 'paul'));
        $ceilings = $this->ceilings();

        self::assertSame(3_000_000, $ceilings->spentToday()->micros);
        self::assertSame(2_000_000, $ceilings->spentToday(TestPurpose::Chat)->micros);
        self::assertSame(2_000_000, $ceilings->spentToday(account: 'anne')->micros);
        self::assertSame(1_000_000, $ceilings->spentToday(TestPurpose::Chat, 'paul')->micros);
        self::assertSame(1_000_000, Ceilings::moneyOf(new Money(1_000_000, Currency::Usd), $this->store->current()?->settings() ?? self::fail())?->micros);
    }

    public function testEachPersonHasHerOwnDailyCeilingOverAllAndForEachPurpose(): void
    {
        $gateway = $this->gateway(['accounts' => ['daily' => 2.0, 'purposes' => ['chat' => 1.0]]]);
        $anne = new CallContext(account: 'anne');
        $gateway->ask(TestPurpose::Chat, 'Un', context: $anne);
        $chat = self::failureOf(static fn () => $gateway->ask(TestPurpose::Chat, 'Deux', context: $anne));
        $gateway->ask(TestPurpose::Sorting, 'Trois', context: $anne);
        $all = self::failureOf(static fn () => $gateway->ask(TestPurpose::Sorting, 'Quatre', context: $anne));
        $gateway->ask(TestPurpose::Chat, 'Cinq', context: new CallContext(account: 'paul'));
        $gateway->ask(TestPurpose::Chat, 'Six');

        self::assertInstanceOf(CeilingReached::class, $chat);
        self::assertSame('Le plafond du jour de l\'usage « chat » pour cette personne est atteint : 1.00 USD dépensés pour 1.00 USD permis.', $chat->getMessage());
        self::assertInstanceOf(CeilingReached::class, $all);
        self::assertSame('Le plafond du jour de cette personne est atteint : 2.00 USD dépensés pour 2.00 USD permis.', $all->getMessage());
        self::assertCount(4, $this->client->getCalls(), 'les plafonds d\'une personne ne retiennent ni les autres, ni un appel sans personne');
        self::assertInstanceOf(CeilingReached::class, $this->ceilings()->refusal(TestPurpose::Chat, null, 'paul'));
        self::assertNull($this->ceilings()->refusal(TestPurpose::Sorting, 0.5, 'paul'));
        self::assertContains('Un plafond par personne vise l\'usage « inconnu », que l\'application ne déclare pas.', SettingsFaults::of(self::document(['accounts' => ['purposes' => ['inconnu' => 1.0]]]), StagedTestPurpose::class, ['mock']));
        self::assertSame(0.25, $this->settingsWith(['urgent' => 0.25])->urgentReserve()?->amount());
        self::assertNull($this->settingsWith([])->urgentReserve());

        $merged = MissingSettings::merge(self::document(['accounts' => ['purposes' => ['wake' => 0.5]], 'urgent' => 0.1]), self::document([]), [new SettingsVersion('v1', new \DateTimeImmutable(), 'console:import', null, self::document([]))]);
        self::assertSame(['wake' => 0.5], $merged['document']['ceilings']['accounts']['purposes'], 'l\'import ajoute les plafonds par personne qui manquent');
        self::assertSame(0.1, $merged['document']['ceilings']['urgent']);
    }

    public function testEachPersonHasHerOwnCeilingOfTheMonthWhichStartsAgainOnTheFirst(): void
    {
        $gateway = $this->gateway(['accounts' => ['monthly' => 2.0]]);
        $anne = new CallContext(account: 'anne');
        $this->clock->modify('2026-11-30 23:59:00');
        $gateway->ask(TestPurpose::Sorting, 'Le mois d\'avant', context: $anne);
        $this->clock->modify('2026-12-01 00:00:00');
        $gateway->ask(TestPurpose::Chat, 'Un', context: $anne);
        $this->clock->modify('2026-12-21 10:00:00');
        $tooMuch = $this->ceilings()->refusal(TestPurpose::Sorting, 1.0, 'anne');
        $gateway->ask(TestPurpose::Sorting, 'Deux', context: $anne);
        $refused = self::failureOf(static fn () => $gateway->ask(TestPurpose::Sorting, 'Trois', context: $anne));
        $gateway->ask(TestPurpose::Sorting, 'Une autre personne', context: new CallContext(account: 'paul'));
        $gateway->ask(TestPurpose::Sorting, 'Sans personne');

        self::assertInstanceOf(CeilingReached::class, $tooMuch, 'l\'estimation compte aussi pour le mois');
        self::assertInstanceOf(CeilingReached::class, $refused);
        self::assertSame('Le plafond du mois de cette personne est atteint : 2.00 USD dépensés pour 2.00 USD permis.', $refused->getMessage());
        self::assertFalse($refused->hourly);
        self::assertSame(2.0, $this->ceilings()->spentThisMonth('anne')->amount(), 'tous usages ensemble, sans le mois d\'avant');

        $this->clock->modify('2027-01-01 00:00:00');
        self::assertNull($this->ceilings()->refusal(TestPurpose::Sorting, 1.0, 'anne'), 'le mois recommence le 1er à minuit');
    }

    public function testTheCeilingOfTheMonthAloneBoundsTheCallsUnderWayOfAPerson(): void
    {
        $slots = new CallSlots(new ArrayAdapter());
        $gateway = $this->gateway(['accounts' => ['monthly' => 1000.0]], slots: $slots);

        for ($made = 0; $made < CallSlots::PER_PERSON; ++$made) {
            $slots->take($this->openCall('anne'));
        }

        self::assertInstanceOf(CeilingReached::class, self::failureOf(static fn () => $gateway->ask(TestPurpose::Sorting, 'Bonjour', [], new CallContext('anne'))));
    }

    public function testACeilingAtZeroLetsNoCallLeave(): void
    {
        foreach ([['daily' => 0.0], ['purposes' => ['sorting' => 0.0]], ['accounts' => ['daily' => 0.0]], ['accounts' => ['monthly' => 0.0]]] as $ceilings) {
            $gateway = $this->gateway($ceilings);

            self::assertInstanceOf(CeilingReached::class, self::failureOf(static fn () => $gateway->ask(TestPurpose::Sorting, 'Bonjour', context: new CallContext(account: 'anne'))));
            self::assertCount(0, $this->client->getCalls());
        }
    }

    public function testImportingTheDeclarationAddsTheReserveAndTheGesturesThatAreMissing(): void
    {
        $current = self::document(['daily' => 3.0]);
        $file = self::document(['daily' => 5.0, 'reserve' => ['amount' => 1.0, 'purposes' => ['chat']], 'gestures' => ['check_note' => ['max' => 3]]]);

        $merged = MissingSettings::merge($file, $current, [new SettingsVersion('v1', new \DateTimeImmutable(), 'console:import', null, $current)]);

        self::assertSame(3.0, $merged['document']['ceilings']['daily'], 'une valeur déjà là ne change pas');
        self::assertSame(1.0, $merged['document']['ceilings']['reserve']['amount']);
        self::assertSame(3, $merged['document']['ceilings']['gestures']['check_note']['max']);
    }

    public function testAPersonHasOnlySoManyCallsUnderWayAtOnceSoTheyCannotAllSlipUnderACeiling(): void
    {
        $slots = new CallSlots(new ArrayAdapter());
        $gateway = $this->gateway(['daily' => 1000.0], slots: $slots);
        $under = [];

        for ($made = 0; $made < CallSlots::PER_PERSON; ++$made) {
            $under[] = $call = $this->openCall('anne');
            self::assertTrue($slots->take($call));
        }

        $refusal = self::failureOf(static fn () => $gateway->ask(TestPurpose::Sorting, 'Bonjour', [], new CallContext('anne')));
        self::assertInstanceOf(CeilingReached::class, $refusal);
        self::assertTrue($refusal->hourly, 'un travail remis reprend bientôt, sans attendre demain');
        self::assertSame(Outcome::Refused, $this->log->records()[0]->outcome);

        $gateway->ask(TestPurpose::Sorting, 'Bonjour', [], new CallContext('paul'));
        $gateway->ask(TestPurpose::Sorting, 'Bonjour');
        $slots->release($under[3]);
        $gateway->ask(TestPurpose::Sorting, 'Bonjour', [], new CallContext('anne'));
        $gateway->ask(TestPurpose::Sorting, 'Bonjour', [], new CallContext('anne'));
        self::assertCount(4, $this->client->getCalls(), 'un appel fini rend sa place');
    }

    public function testATrialIsStoppedByNoCeilingWhileItLastsAndItsCallsAreStillWritten(): void
    {
        $gateway = $this->trialGateway($trial = new TrialSettings($this->store, 'dev'));
        $ask = static fn () => $gateway->ask(TestPurpose::Sorting, 'Un', context: new CallContext(account: 'anne'));

        self::assertInstanceOf(CeilingReached::class, self::failureOf($ask), 'les plafonds de départ arrêtent tout');

        $trial->withoutCeilings(static function () use ($ask): void {
            $ask();
            $ask();
        });
        self::assertSame([Outcome::Refused, Outcome::Answered, Outcome::Answered], array_map(static fn ($record): Outcome => $record->outcome, $this->log->records()));
        self::assertSame(2_000_000, $this->ceilings()->spentToday()->micros, 'ce que l\'essai coûte se lit au journal');

        self::assertInstanceOf(\RuntimeException::class, self::failureOf(static fn () => $trial->withoutCeilings(static fn () => throw new \RuntimeException())));
        self::assertInstanceOf(CeilingReached::class, self::failureOf($ask), 'l\'essai fini, même cassé, les plafonds reviennent');
    }

    #[TestWith(['prod'])]
    #[TestWith(['staging'])]
    public function testOutsideDevelopmentATrialKeepsEveryCeiling(string $environment): void
    {
        $gateway = $this->trialGateway($trial = new TrialSettings($this->store, $environment));

        self::assertInstanceOf(CeilingReached::class, self::failureOf(static fn () => $trial->withoutCeilings(static fn () => $gateway->ask(TestPurpose::Sorting, 'Un'))));
    }

    public function testATrialChangesNothingElseOfTheSettingsAndCannotSaveThem(): void
    {
        $this->settingsWith(['daily' => 1.0, 'answer' => 0.5, 'mcp_per_minute' => 5, 'gestures' => ['check_note' => ['max' => 3]]]);
        $trial = new TrialSettings($this->store, 'dev');
        $usual = $this->store->current() ?? throw new \LogicException();
        $read = $trial->withoutCeilings(static fn () => $trial->current()) ?? throw new \LogicException();

        self::assertEquals(array_diff_key($usual->document, ['ceilings' => 1]), array_diff_key($read->document, ['ceilings' => 1]));
        self::assertNull($read->settings()->daily);
        self::assertSame(['check_note' => ['max' => 3, 'hours' => null]], $read->settings()->gestureLimits());
        self::assertSame(5, $read->settings()->mcpCallsPerMinute());
        self::assertNotNull($read->settings()->answerCeilingFor(TestPurpose::Sorting));

        self::assertInstanceOf(\LogicException::class, self::failureOf(static fn () => $trial->withoutCeilings(static fn () => $trial->add($read))));
        self::assertSame($usual, $this->store->current());
    }

    /**
     * Une porte dont tous les plafonds sont déjà atteints, et qui lit ses réglages par l'essai.
     */
    private function trialGateway(TrialSettings $trial): Gateway
    {
        $this->gateway(['daily' => 0.0, 'purposes' => ['sorting' => 0.0], 'reserve' => ['amount' => 0.0], 'accounts' => ['daily' => 0.0, 'monthly' => 0.0, 'purposes' => ['sorting' => 0.0]], 'person_hourly' => 1]);
        $platform = new Platform([new Provider('mock', [$this->client], [new MockResultConverter()], new FallbackModelCatalog())], new CatalogBasedModelRouter());

        return new Gateway($trial, new ServiceLocator(['mock' => static fn (): PlatformInterface => $platform]), new Ceilings($this->log, $this->clock, $trial), $this->log, $this->clock);
    }

    public function testAFailedCallGivesItsPlaceBack(): void
    {
        $slots = new CallSlots(new ArrayAdapter());
        $gateway = $this->gateway(['daily' => 1000.0], slots: $slots, answer: static fn (): TextResult => throw new \RuntimeException('panne'));

        for ($made = 0; $made <= CallSlots::PER_PERSON; ++$made) {
            self::assertNotInstanceOf(CeilingReached::class, self::failureOf(static fn () => $gateway->ask(TestPurpose::Sorting, 'Bonjour', [], new CallContext('anne'))));
        }
    }

    public function testAStreamGivenUpGivesItsPlaceBackBeforeThePersonIsRefused(): void
    {
        $gateway = $this->gateway(['daily' => 1000.0], slots: new CallSlots(new ArrayAdapter()), answer: static fn (): StreamResult => new StreamResult((static function (): \Generator {
            yield new TextDelta('un');
            yield new TextDelta('deux');
        })()));
        gc_disable();

        try {
            for ($made = 0; $made <= CallSlots::PER_PERSON; ++$made) {
                $content = $gateway->stream(TestPurpose::Sorting, 'Bonjour', [], new CallContext('anne'))->getContent();
                self::assertInstanceOf(TextDelta::class, $content->current());
                unset($content);
            }
        } finally {
            gc_enable();
        }
    }

    private function openCall(string $account): OpenCall
    {
        $settings = $this->store->current()?->settings() ?? throw new \LogicException();

        return new OpenCall(TestPurpose::Sorting, $settings->routeFor(TestPurpose::Sorting) ?? throw new \LogicException(), $settings->exchange, new CallContext($account), $this->clock->now(), 0);
    }

    /**
     * @param array<string, mixed>               $ceilings
     * @param (\Closure(): ResultInterface)|null $answer
     */
    private function gateway(array $ceilings, ?ActingAccount $acting = null, ?CallSlots $slots = null, ?\Closure $answer = null): Gateway
    {
        $this->settingsWith($ceilings);
        $this->client = new MockModelClient($answer ?? static function (): TextResult {
            $result = new TextResult('ok');
            $result->getMetadata()->add('token_usage', new TokenUsage(promptTokens: 1_000_000, completionTokens: 0));

            return $result;
        });
        $platform = new Platform([new Provider('mock', [$this->client], [new MockResultConverter()], new FallbackModelCatalog())], new CatalogBasedModelRouter());

        return new Gateway($this->store, new ServiceLocator(['mock' => static fn (): PlatformInterface => $platform]), $this->ceilings(), $this->log, $this->clock, acting: $acting, slots: $slots);
    }

    /**
     * @param array<string, mixed> $ceilings
     * @param list<string>         $fallbacks
     */
    private function claudeGateway(\Closure $http, array $ceilings = [], array $fallbacks = []): Gateway
    {
        $model = ['model' => 'claude-haiku-4-5', 'platform' => 'anthropic', 'family' => 'claude', 'prices' => [['since' => '2026-01-01', 'currency' => 'USD', 'input' => 1.0, 'output' => 10.0]]];
        $role = ['model' => 'claude', 'fallbacks' => $fallbacks];
        $this->store->add(new SettingsVersion('v1', $this->clock->now(), 'test', null, SettingsSchema::normalize([
            'currency' => 'USD',
            'zones' => ['default' => 'any'],
            'roles' => ['light' => $role, 'standard' => $role, 'strong' => $role],
            'models' => ['claude' => $model, 'secours' => $model],
            'ceilings' => $ceilings,
        ])));
        $client = new MockHttpClient($http);

        return new Gateway($this->store, new ServiceLocator(['anthropic' => static fn (): PlatformInterface => AnthropicFactory::createPlatform('cle-test', $client)]), $this->ceilings(), $this->log, $this->clock);
    }

    private function ceilings(): Ceilings
    {
        return new Ceilings($this->log, $this->clock, $this->store);
    }

    private function quota(): GestureQuota
    {
        return new GestureQuota(new InMemoryGestures(), $this->store, $this->clock);
    }

    /**
     * @param array<string, mixed> $ceilings
     */
    private function settingsWith(array $ceilings): \ArnaudMoncondhuy\Synapse\Settings
    {
        $version = new SettingsVersion('v'.(\count($this->store->history()) + 1), $this->clock->now(), 'test', null, self::document($ceilings));
        $this->store->add($version);

        return $version->settings();
    }

    /**
     * @param array<string, mixed> $ceilings
     *
     * @return array<string, mixed>
     */
    private static function document(array $ceilings): array
    {
        return SettingsSchema::normalize([
            'currency' => 'USD',
            'zones' => ['default' => 'any'],
            'roles' => ['light' => ['model' => 'm'], 'standard' => ['model' => 'm'], 'strong' => ['model' => 'm']],
            'models' => ['m' => ['platform' => 'mock', 'family' => 'gemini', 'prices' => [['since' => '2026-01-01', 'currency' => 'USD', 'input' => 1.0, 'output' => 10.0]]]],
            'ceilings' => $ceilings,
        ]);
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
