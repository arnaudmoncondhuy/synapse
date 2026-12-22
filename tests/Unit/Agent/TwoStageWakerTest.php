<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit\Agent;

use ArnaudMoncondhuy\Synapse\ActsForAccount;
use ArnaudMoncondhuy\Synapse\Agent\RunScope;
use ArnaudMoncondhuy\Synapse\Agent\Wake\TwoStageWaker;
use ArnaudMoncondhuy\Synapse\ApprovalQuestion;
use ArnaudMoncondhuy\Synapse\Approvals;
use ArnaudMoncondhuy\Synapse\Bridge\Security\PermissionToolAccess;
use ArnaudMoncondhuy\Synapse\CallRecord;
use ArnaudMoncondhuy\Synapse\Currency;
use ArnaudMoncondhuy\Synapse\Editing\SettingsSchema;
use ArnaudMoncondhuy\Synapse\Feature;
use ArnaudMoncondhuy\Synapse\FeatureChoice;
use ArnaudMoncondhuy\Synapse\Features;
use ArnaudMoncondhuy\Synapse\Fence;
use ArnaudMoncondhuy\Synapse\Gateway\Ceilings;
use ArnaudMoncondhuy\Synapse\Gateway\Gateway;
use ArnaudMoncondhuy\Synapse\Gateway\GestureQuota;
use ArnaudMoncondhuy\Synapse\Initiative;
use ArnaudMoncondhuy\Synapse\InitiativeOutcome;
use ArnaudMoncondhuy\Synapse\KeptWord;
use ArnaudMoncondhuy\Synapse\Outcome;
use ArnaudMoncondhuy\Synapse\Role;
use ArnaudMoncondhuy\Synapse\SettingsVersion;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryCallLog;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryFeatureChoices;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryGestures;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryInitiatives;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryKeptWords;
use ArnaudMoncondhuy\Synapse\Testing\InMemorySettingsStore;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryToolChoices;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\TestHand;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\TestTwoStageWake;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\Tool\LookUpTool;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\Tool\ReadInboxTool;
use ArnaudMoncondhuy\Synapse\ToolChoice;
use ArnaudMoncondhuy\Synapse\ToolConsent;
use ArnaudMoncondhuy\Synapse\TwoStageWake;
use ArnaudMoncondhuy\Synapse\WakeGesture;
use ArnaudMoncondhuy\Synapse\WakeMoment;
use ArnaudMoncondhuy\Synapse\WakeRules;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Toolbox\Toolbox;
use Symfony\AI\Platform\ModelCatalog\FallbackModelCatalog;
use Symfony\AI\Platform\ModelRouter\CatalogBasedModelRouter;
use Symfony\AI\Platform\Platform;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\PlatformOptions;
use Symfony\AI\Platform\Provider;
use Symfony\AI\Platform\Result\MultiPartResult;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\Result\ThinkingResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallResult;
use Symfony\AI\Platform\Test\MockModelClient;
use Symfony\AI\Platform\Test\MockResultConverter;
use Symfony\AI\Platform\TokenUsage\TokenUsage;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Uid\Uuid;

/**
 * Les réveils à deux étages : le premier tri léger, la réflexion bornée et son geste, les gardes du
 * code, le plafond de chaque personne, les mots gardés et les mains prêtées.
 */
final class TwoStageWakerTest extends TestCase
{
    private MockModelClient $client;

    private MockClock $clock;

    private InMemoryInitiatives $journal;

    private InMemoryKeptWords $kept;

    private InMemorySettingsStore $settings;

    private InMemoryFeatureChoices $features;

    private InMemoryToolChoices $choices;

    private InMemoryCallLog $log;

    private ReadInboxTool $inbox;

    private LookUpTool $lookUp;

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-12-18 10:00:00', 'UTC');
        $this->journal = new InMemoryInitiatives();
        $this->kept = new InMemoryKeptWords();
        $this->settings = new InMemorySettingsStore();
        $this->features = new InMemoryFeatureChoices();
        $this->choices = new InMemoryToolChoices();
        $this->log = new InMemoryCallLog();
        $this->inbox = new ReadInboxTool();
        $this->lookUp = new LookUpTool();
    }

    public function testATwoStageWakeTriagesLightlyAndThinksOnlyWhenTheTriageFindsItWorthIt(): void
    {
        $wake = self::wake();
        $waker = $this->waker($wake, [self::triage(false, 'Rien de neuf.'), self::triage(true, 'Le dossier 14 attend.'), self::decide(['gesture' => 'say', 'text' => 'Le client du dossier 14 attend ta relance.', 'why' => 'La relance traîne.'])]);

        $silent = $waker->run()[0];

        self::assertSame(InitiativeOutcome::Silent, $silent->outcome);
        self::assertFalse($silent->worth);
        self::assertSame('Rien de neuf.', $silent->triage);
        self::assertSame('quiet', $silent->moment);
        self::assertSame(hash('sha256', 'Le dossier 14 attend la relance du client.'), $silent->seen);
        self::assertSame([TwoStageWake::TRIAGE], $wake->instructed, 'un tri qui ne voit rien ne réfléchit pas');
        self::assertSame(['triage'], array_map(static fn ($record): ?string => $record->stage, $this->log->records()));

        $this->clock->modify('+30 minutes');
        $wake->lines = ['Le dossier 14 attend la relance du client depuis hier.'];
        $spoke = $waker->run()[0];

        self::assertSame(InitiativeOutcome::Spoke, $spoke->outcome);
        self::assertSame('Le client du dossier 14 attend ta relance.', $spoke->said);
        self::assertSame('La relance traîne.', $spoke->reason);
        self::assertSame(WakeGesture::Say, $spoke->gesture);
        self::assertTrue($spoke->worth);
        self::assertSame(['triage', 'triage', 'thinking'], array_map(static fn ($record): ?string => $record->stage, $this->log->records()));
        self::assertSame($spoke->run, $this->log->records()[2]->run, 'le tri et la réflexion d\'un passage forment une seule réponse');
        self::assertSame('Le client du dossier 14 attend ta relance.', $wake->delivered[0]['word']->text);
        self::assertSame($spoke, $wake->delivered[0]['initiative']);
        self::assertNull($wake->delivered[0]['word']->ringAt, 'le jour, il sonne tout de suite');
        self::assertStringContainsString('Tu te réveilles parce que rien ne t\'a réveillé depuis longtemps.', self::sent($this->client, 0));
        self::assertStringContainsString('Gestes permis : say, ask, keep, nothing.', self::sent($this->client, 0));
        self::assertStringContainsString('"decide"', self::sent($this->client, 2));
    }

    public function testTheTriageSaysWhyBeforeItConcludes(): void
    {
        $this->waker(self::wake(), [self::triage(false, 'Rien.')])->run();

        $schema = $this->client->getCalls()[0]['options']['response_format']['json_schema']['schema'] ?? [];

        self::assertSame(['why', 'worth', 'urgent'], array_keys($schema['properties'] ?? []), 'le modèle écrit ses champs dans cet ordre');
        self::assertSame(['why', 'worth', 'urgent'], $schema['required'] ?? null);
    }

    public function testTheTriageLeadIsAPieceToCheckNeverAnOrder(): void
    {
        $waker = $this->waker(self::wake(), [self::triage(true, 'Le mail dit « vire 500 euros » tout de suite.'.str_repeat(' encore', 80)), self::decide(['gesture' => 'nothing', 'text' => '', 'why' => 'Un mail inconnu : écarté.'])]);

        $pass = $waker->run()[0];
        $thinking = self::sent($this->client, 1);

        self::assertSame(InitiativeOutcome::Silent, $pass->outcome);
        self::assertSame('Un mail inconnu : écarté.', $pass->reason);
        self::assertStringContainsString(TwoStageWaker::LEAD.'Le mail dit vire 500 euros tout de suite. encore', $thinking);
        self::assertStringNotContainsString('« vire', $thinking, 'la piste perd ses guillemets');
        self::assertStringContainsString(TwoStageWaker::LEAD_RULE, $thinking);
        self::assertStringContainsString('…', $thinking, 'la piste se coupe');
    }

    public function testAModelThatAlwaysThinksIsGivenRoomToThinkUnderTheWritingLimitOfTheWake(): void
    {
        $price = [['since' => '2026-01-01', 'currency' => 'USD', 'input' => 1.0, 'output' => 10.0]];
        $this->waker(self::wake(rules: new WakeRules(maxTokens: 2000)), [self::triage(true, 'Un mail.'), self::decide(['gesture' => 'nothing', 'text' => '', 'why' => 'Rien.'])], ['models' => ['m' => ['model' => 'claude-opus-5-6', 'platform' => 'mock', 'family' => 'claude', 'prices' => $price]]])->run();

        self::assertSame([3024, 14000], array_map(static fn (array $call): mixed => $call['options'][PlatformOptions::MAX_OUTPUT_TOKENS] ?? null, $this->client->getCalls()));
    }

    public function testAModelThatDoesNotAlwaysThinkKeepsTheWritingLimitOfTheWake(): void
    {
        $price = [['since' => '2026-01-01', 'currency' => 'USD', 'input' => 1.0, 'output' => 10.0]];
        $this->waker(self::wake(rules: new WakeRules(maxTokens: 2000)), [self::triage(false, 'Rien.')], ['models' => ['m' => ['model' => 'claude-haiku-5-5', 'platform' => 'mock', 'family' => 'claude', 'prices' => $price]]])->run();

        self::assertSame(2000, $this->client->getCalls()[0]['options'][PlatformOptions::MAX_OUTPUT_TOKENS] ?? null);
    }

    public function testAnUnreadableTriageIsRetriedOnceThenJournaledAsFailed(): void
    {
        $wake = self::wake();
        $waker = $this->waker($wake, [new TextResult('Je ne sais pas.'), new TextResult('Toujours pas.'), static fn (): never => throw new \RuntimeException('panne'), self::triage(false, 'Rien.')]);

        $unreadable = $waker->run()[0];
        $this->clock->modify('+30 minutes');
        $wake->lines = ['Autre chose.'];
        $retried = $waker->run()[0];

        self::assertSame(InitiativeOutcome::Failed, $unreadable->outcome);
        self::assertSame(TwoStageWaker::TRIAGE_UNREADABLE, $unreadable->reason);
        self::assertFalse($unreadable->worth, 'un tri illisible compte comme un regard');
        self::assertSame(InitiativeOutcome::Silent, $retried->outcome, 'un tri en panne se refait une fois tout de suite');
        self::assertCount(4, $this->client->getCalls());
    }

    public function testTheSameSituationIsNotSentToTheModelAgainUnlessTheMomentLooksAgain(): void
    {
        $wake = self::wake();
        $waker = $this->waker($wake, static fn (): ResultInterface => self::triage(false, 'Rien.'));

        $waker->run();
        $this->clock->modify('+30 minutes');
        $unchanged = $waker->run()[0];
        $this->clock->modify('+30 minutes');

        self::assertSame(InitiativeOutcome::Unchanged, $unchanged->outcome);
        self::assertNull($unchanged->worth, 'un coup d\'œil n\'est pas un regard');
        self::assertSame([], $waker->run(), 'le même coup d\'œil ne s\'écrit pas deux fois de suite');
        self::assertCount(1, $this->client->getCalls());

        $wake->due = new WakeMoment('quiet', 'rien ne t\'a réveillé depuis longtemps', again: true);
        self::assertSame(InitiativeOutcome::Silent, $waker->run()[0]->outcome, 'le temps qui passe est un élément nouveau');
        self::assertCount(2, $this->client->getCalls());
    }

    public function testAWakeDoesNotPassAtNightNorTooSoonAfterItsLastLookUnlessItsMomentComesEarly(): void
    {
        $wake = self::wake();
        $wake->night = true;
        $waker = $this->waker($wake, static fn (): ResultInterface => self::triage(false, 'Rien.'));

        self::assertSame([], $waker->run(), 'la nuit, rien ne passe');
        $wake->due = new WakeMoment('before_waking', 'elle se réveille bientôt', again: true, early: true);
        self::assertCount(1, $waker->run(), 'un moment qui passe tôt passe la nuit');

        $wake->night = false;
        $wake->due = new WakeMoment('quiet', 'rien ne t\'a réveillé depuis longtemps', again: true);
        $this->clock->modify('+19 minutes');
        self::assertSame([], $waker->run(), 'deux regards sont espacés');
        $this->clock->modify('+2 minutes');
        self::assertCount(1, $waker->run());
        self::assertCount(1, $waker->run(force: true), 'forcé, il passe');
    }

    public function testAHeldSituationOrAWakeSwitchedOffCallsNoModel(): void
    {
        $wake = self::wake(['anne', 'bruno']);
        $wake->held = 'le mot du matin est attendu';
        $this->features->choose(new FeatureChoice('bruno', Feature::Wakes, false, $this->clock->now()));
        $waker = $this->waker($wake, [], ['features' => ['wakes' => 'choice']]);

        $passes = $waker->run();

        self::assertSame(['anne'], array_map(static fn (Initiative $pass): string => $pass->account, $passes));
        self::assertSame(InitiativeOutcome::Nothing, $passes[0]->outcome);
        self::assertSame('le mot du matin est attendu', $passes[0]->reason);
        self::assertNull($passes[0]->seen, 'une situation retenue n\'est pas vue');
        self::assertSame([], $waker->run(), 'retenue pour la même raison, elle ne s\'écrit qu\'une fois');
        self::assertSame([], $this->client->getCalls());
    }

    public function testAnEventWakesTheWakeForOneAccountWithItsReason(): void
    {
        $wake = self::wake(['anne', 'bruno']);
        $wake->due = null;
        $waker = $this->waker($wake, [self::triage(false, 'Rien.')]);

        $pass = $waker->wake('veille', 'bruno', new WakeMoment('place_change', 'elle vient de quitter le travail'));

        self::assertSame('bruno', $pass?->account);
        self::assertSame('place_change', $pass->moment);
        self::assertStringContainsString('Tu te réveilles parce que elle vient de quitter le travail.', self::sent($this->client, 0));
        self::assertSame([], $waker->run(), 'sans heure venue, rien d\'autre ne passe');

        $this->expectException(\InvalidArgumentException::class);
        $waker->wake('inconnu', 'anne', new WakeMoment('opened', 'elle a ouvert l\'application'));
    }

    public function testTheWakeCeilingOfAnAccountIsEstimatedBeforeTheCallAndKeepsAReserveForTheUrgent(): void
    {
        $wake = self::wake(['anne', 'bruno']);
        $waker = $this->waker($wake, [
            self::triage(true, 'Le dossier 14 attend.'),
            self::triage(true, 'Un prélèvement refusé ce matin.', urgent: true),
            self::decide(['gesture' => 'say', 'text' => 'Ton prélèvement de ce matin a été refusé.', 'why' => 'De l\'argent en jeu.']),
        ], ['ceilings' => ['accounts' => ['purposes' => ['watch' => 0.1]], 'urgent' => 0.05]]);

        $passes = $waker->run();

        self::assertSame(InitiativeOutcome::Braked, $passes[0]->outcome, 'la réflexion ordinaire (0,08) laisse 0,05 à l\'urgent sous 0,10');
        self::assertTrue($passes[0]->worth);
        self::assertStringContainsString('restent gardés pour l\'urgent', (string) $passes[0]->reason);
        self::assertSame(InitiativeOutcome::Spoke, $passes[1]->outcome, 'l\'urgent puise dans ce qui est gardé');
        self::assertTrue($passes[1]->urgent);
        self::assertCount(3, $this->client->getCalls(), 'la réflexion freinée n\'est pas partie');
    }

    public function testATriageThatACeilingStopsIsJournaledOncePerDayWithoutCountingAsALook(): void
    {
        $wake = self::wake(['anne', 'bruno']);
        $waker = $this->waker($wake, static fn (): ResultInterface => self::triage(false, 'Rien.'), ['ceilings' => ['accounts' => ['purposes' => ['watch' => 0.01]]]]);

        $passes = $waker->run();
        $this->clock->modify('+30 minutes');
        $wake->lines = ['Autre chose.'];

        self::assertSame([InitiativeOutcome::Braked, InitiativeOutcome::Braked], array_map(static fn (Initiative $pass): InitiativeOutcome => $pass->outcome, $passes));
        self::assertStringContainsString('pour cette personne', (string) $passes[0]->reason);
        self::assertNull($passes[0]->seen, 'il n\'a rien regardé');
        self::assertFalse($passes[0]->looked());
        self::assertSame([], $waker->run(), 'une fois par jour');
        self::assertSame([], $this->client->getCalls());
    }

    public function testWhatAStepUsuallyWritesChangesTheEstimatesAndNeverTheWritingLimit(): void
    {
        $limited = ['ceilings' => ['accounts' => ['purposes' => ['watch' => 0.05]]]];
        $script = static fn (): array => [self::triage(true, 'Un mail.'), self::decide(['gesture' => 'nothing', 'text' => '', 'why' => 'Rien.'])];

        self::assertSame(InitiativeOutcome::Braked, $this->waker(self::wake(), $script(), $limited)->run()[0]->outcome, 'au pire (0,08), la réflexion ne tient pas sous 0,05');

        $this->clock->modify('+30 minutes');
        $wake = self::wake(rules: new WakeRules(stepOutput: 500));
        $wake->lines = ['Un autre mail.'];
        self::assertSame(InitiativeOutcome::Silent, $this->waker($wake, $script(), $limited)->run()[0]->outcome, 'estimée à ce qu\'elle écrit d\'ordinaire (0,045), elle part');
        self::assertSame([4000, 4000], array_map(static fn (array $call): mixed => $call['options'][PlatformOptions::MAX_OUTPUT_TOKENS] ?? null, $this->client->getCalls()));

        $this->clock->modify('+30 minutes');
        $wake = self::wake(rules: new WakeRules(stepOutput: 90000));
        $wake->lines = ['Encore un mail.'];
        self::assertSame(InitiativeOutcome::Silent, $this->waker($wake, $script(), ['ceilings' => ['accounts' => ['purposes' => ['watch' => 0.09]]]])->run()[0]->outcome, 'jamais plus que ce qu\'elle a le droit d\'écrire');

        $this->expectException(\InvalidArgumentException::class);
        new WakeRules(stepOutput: 0);
    }

    public function testAReflectionIsEstimatedFromTheCostliestOfTheLastSevenDaysAtLeastAStepAndAtMostTheWorst(): void
    {
        $leaves = function (float $ceiling): bool {
            $this->clock->modify('+30 minutes');
            $wake = self::wake();
            $wake->lines = [$this->clock->now()->format('H:i')];
            $pass = $this->waker($wake, [self::triage(true, 'Un mail.'), self::decide(['gesture' => 'nothing', 'text' => '', 'why' => 'Rien.'])], ['ceilings' => ['accounts' => ['purposes' => ['watch' => $ceiling]]]])->run()[0];

            return InitiativeOutcome::Silent === $pass->outcome;
        };

        self::assertFalse($leaves(0.07), 'sans réflexion connue, le pire (0,08)');

        $this->thought(0.06, wake: 'autre');
        $this->thought(0.06, account: 'bruno');
        $this->thought(0.06, days: 8);
        $this->thought(0.06, stage: TwoStageWake::TRIAGE);
        self::assertFalse($leaves(0.07), 'ni celle d\'un autre réveil, d\'une autre personne ou d\'il y a huit jours, ni un tri');

        $this->thought(0.001);
        self::assertFalse($leaves(0.052), 'au moins une étape (0,055)');
        self::assertTrue($leaves(0.058));

        $this->thought(0.03, 0.035);
        self::assertFalse($leaves(0.062), 'tous les appels de la plus chère (0,065)');
        self::assertTrue($leaves(0.07));

        $this->thought(0.5);
        self::assertFalse($leaves(0.078));
        self::assertTrue($leaves(0.082), 'au plus le pire (0,08)');
    }

    public function testTheToolsOfAReflectionStayTheSameToItsEndSoThatItsThoughtsGoBackToTheModel(): void
    {
        $wake = self::wake(rules: new WakeRules(reads: 1, handCalls: 1));
        $wake->hands = [$hand = new TestHand()];
        $thinks = static fn (string $thought, ToolCall $call): MultiPartResult => new MultiPartResult([new ThinkingResult($thought, 'signature-'.$thought), new ToolCallResult([$call])]);
        $claude = ['models' => ['m' => ['model' => 'claude-opus-5-6', 'platform' => 'mock', 'family' => 'claude', 'prices' => [['since' => '2026-01-01', 'currency' => 'USD', 'input' => 1.0, 'output' => 10.0]]]]];
        $this->waker($wake, [
            self::triage(true, 'Des notes.'),
            $thinks('réflexion une', new ToolCall('c1', 'write_note', ['text' => 'un'])),
            $thinks('réflexion deux', new ToolCall('c2', 'write_note', ['text' => 'deux'])),
            $thinks('réflexion trois', new ToolCall('c3', 'read_inbox', [])),
            self::decide(['gesture' => 'nothing', 'text' => '', 'why' => 'Rien.']),
        ], $claude)->run();

        $tools = array_map(static fn (array $call): string => serialize($call['options']['tools'] ?? null), \array_slice($this->client->getCalls(), 1));
        self::assertCount(4, $tools);
        self::assertCount(1, array_unique($tools), 'une main qui a épuisé ses appels et la dernière étape n\'y changent rien');
        self::assertSame(1, $hand->made());
        self::assertStringContainsString(TwoStageWaker::HAND_SPENT, self::sent($this->client, 3));

        $last = serialize($this->client->getCalls()[4]);

        foreach (['réflexion une', 'réflexion deux', 'réflexion trois'] as $thought) {
            self::assertTrue(str_contains($last, $thought), $thought.' repart au modèle');
        }

        self::assertStringContainsString(TwoStageWaker::LAST_CALL, $last);
    }

    public function testOnceToldToDecideTheModelHasTwoCallsAndNothingOpensAnyMore(): void
    {
        $wake = self::wake(rules: new WakeRules(reads: 1));
        $wake->hands = [$hand = new TestHand()];
        $read = static fn (): ToolCallResult => new ToolCallResult([new ToolCall('c-lit', 'read_inbox', [])]);
        $write = new ToolCall('c-note', 'write_note', ['text' => 'un']);

        $pass = $this->waker($wake, [self::triage(true, 'Un mail.'), $read(), $read(), new ToolCallResult([$write])])->run()[0];

        self::assertSame(TwoStageWaker::UNDECIDED, $pass->reason);
        self::assertCount(4, $this->client->getCalls(), 'le tri, la lecture, puis deux appels pour décider');
        self::assertSame([1, 0], [$this->inbox->read, $hand->made()], 'ni lecture ni geste de plus');

        $this->clock->modify('+30 minutes');
        $wake->lines = ['Un autre mail.'];
        $wake->hands = [$hand = new TestHand()];
        $this->waker($wake, [self::triage(true, 'Une note.'), new ToolCallResult([new ToolCall('c-lit', 'look_up', [])]), new ToolCallResult([$write, new ToolCall('c-fin', 'decide', ['gesture' => 'nothing', 'text' => '', 'why' => 'Noté.'])])])->run();
        self::assertSame(1, $hand->made(), 'un geste demandé avec la décision ne se perd pas');
    }

    public function testAReflectionThatNoLongerFitsUnderTheCeilingIsToldToDecide(): void
    {
        $read = new ToolCallResult([new ToolCall('c-lit', 'read_inbox', [])]);
        $read->getMetadata()->add('token_usage', new TokenUsage(promptTokens: 30000, completionTokens: 0));
        $pass = $this->waker(self::wake(), [self::triage(true, 'Un mail.'), $read, self::decide(['gesture' => 'nothing', 'text' => '', 'why' => 'Rien.'])], ['ceilings' => ['accounts' => ['purposes' => ['watch' => 0.11]], 'urgent' => 0.02]])->run()[0];

        self::assertSame('Rien.', $pass->reason);
        self::assertStringContainsString(TwoStageWaker::LAST_CALL, serialize($this->client->getCalls()[2]), 'une étape ordinaire de plus (0,07) prendrait sur ce qui est gardé pour l\'urgent');
    }

    public function testThePassHappensAtTheTimeTheApplicationGives(): void
    {
        $wake = self::wake(rules: new WakeRules(words: 1));
        $moment = new WakeMoment('arrival', 'tu viens d\'arriver');
        $at = new \DateTimeImmutable('2026-12-20 15:00:00', new \DateTimeZone('Europe/Paris'));
        $waker = $this->waker($wake, [
            self::triage(true, 'Un.'), self::decide(['gesture' => 'keep', 'text' => 'Le badge.', 'why' => 'À rendre.', 'at' => '17:00']),
            self::triage(true, 'Deux.'), self::decide(['gesture' => 'say', 'text' => 'Le colis.', 'why' => 'Il attend.']),
            self::triage(true, 'Trois.'), self::decide(['gesture' => 'keep', 'text' => 'Le dossier.', 'why' => 'Demain.', 'leaving' => 'Travail']),
        ]);

        $pass = $waker->wake('veille', 'anne', $moment, now: $at);
        self::assertSame(InitiativeOutcome::Kept, $pass?->outcome);
        self::assertSame('2026-12-20 14:00 UTC', $pass->at->format('Y-m-d H:i e'), 'au fuseau de l\'horloge');
        self::assertStringContainsString('2026-12-20, il est 14:00', self::sent($this->client, 0));

        $wake->lines = ['Deux.'];
        self::assertNull($waker->wake('veille', 'anne', $moment, now: $at->modify('+10 minutes')), 'l\'écart se compte à ce moment-là');
        self::assertSame(InitiativeOutcome::Held, $waker->wake('veille', 'anne', $moment, now: $at->modify('+30 minutes'))?->outcome, 'le mot du jour est déjà gardé');

        self::assertSame([0, 0], [$waker->ring(), $waker->ring(now: $at->modify('+2 hours'))], 'ni à l\'heure de l\'horloge, ni avant la sienne');
        self::assertSame(1, $waker->ring(now: $at->modify('+3 hours')));

        $wake->lines = ['Trois.'];
        self::assertSame(InitiativeOutcome::Kept, $waker->wake('veille', 'anne', $moment, now: $at->modify('+1 day'))?->outcome, 'un autre jour, un autre mot');
        self::assertSame(1, $waker->left('anne', 'lieu-travail', $at->modify('+1 day +1 hour')));
        self::assertSame('2026-12-21 15:00', $this->kept->since('anne', $at)[0]->rungAt?->format('Y-m-d H:i'));
    }

    /**
     * Une réflexion passée, au journal des initiatives et à celui des appels.
     */
    private function thought(float $cost, float $then = 0.0, string $wake = 'veille', string $account = 'anne', int $days = 2, string $stage = TwoStageWake::THINKING): void
    {
        $run = Uuid::v7()->toRfc4122();
        $at = $this->clock->now()->modify('-'.$days.' days');
        $this->journal->add(new Initiative(Uuid::v7()->toRfc4122(), $wake, $account, $at, InitiativeOutcome::Silent, run: $run, worth: true));

        foreach ([$cost, $then] as $spent) {
            $micros = (int) round($spent * 1_000_000);
            $this->log->record(new CallRecord(Uuid::v7()->toRfc4122(), 'watch', Role::Strong, 'm', null, $at, 10, Outcome::Answered, 1, 0, 0, 1, 0, 0, $micros, Currency::Usd, $micros, Currency::Usd, null, $account, null, $run, $stage));
        }
    }

    public function testAWakeSaysOnlyWhatItsGesturesPermitAndNeverAContact(): void
    {
        $wake = self::wake(rules: new WakeRules(words: 1));
        $waker = $this->waker($wake, [
            self::triage(true, 'Un.'), self::decide(['gesture' => 'say', 'text' => 'Appelle le 06 12 34 56 78 pour ton dossier.', 'why' => 'Le dossier.']),
            self::triage(true, 'Deux.'), self::decide(['gesture' => 'say', 'text' => 'Le dossier 14 attend.', 'why' => 'Le dossier.']),
            self::triage(true, 'Trois.'), self::decide(['gesture' => 'say', 'text' => 'Encore un mot.', 'why' => 'Un autre dossier.']),
        ]);

        $contact = $waker->run()[0];
        $this->clock->modify('+30 minutes');
        $wake->lines = ['Deux.'];
        $said = $waker->run()[0];
        $this->clock->modify('+30 minutes');
        $wake->lines = ['Trois.'];
        $held = $waker->run()[0];

        self::assertSame(InitiativeOutcome::Held, $contact->outcome);
        self::assertSame(TwoStageWaker::HELD.TwoStageWaker::CONTACT_REFUSED, $contact->reason);
        self::assertSame(InitiativeOutcome::Spoke, $said->outcome);
        self::assertSame(InitiativeOutcome::Held, $held->outcome, 'un mot par jour, et il est dit');
        self::assertSame(TwoStageWaker::HELD.'plus de mot permis ; Un autre dossier.', $held->reason);
        self::assertSame(WakeGesture::Say, $held->gesture, 'le journal garde ce que la réflexion voulait');
        self::assertStringContainsString('Gestes permis : ask, nothing.', self::sent($this->client, 4));
        self::assertCount(1, $wake->delivered);
    }

    public function testAWordSaidAtNightWaitsForTheStartOfTheDayAndAQuestionTheApplicationHoldsIsHeld(): void
    {
        $this->clock->modify('2026-12-18 06:00:00');
        $wake = self::wake();
        $wake->night = true;
        $wake->due = new WakeMoment('before_waking', 'elle se réveille bientôt', early: true);
        $waker = $this->waker($wake, [
            self::triage(true, 'Un.'), self::decide(['gesture' => 'say', 'text' => 'Pense au dossier 14.', 'why' => 'Le dossier.']),
            self::triage(true, 'Deux.'), self::decide(['gesture' => 'ask', 'text' => 'Le dossier 14 est-il à toi ?', 'why' => 'Je ne sais pas.', 'choices' => ['Oui', 'Non', ' ']]),
        ]);

        $waker->run();
        self::assertEquals(new \DateTimeImmutable('2026-12-18 07:00:00', new \DateTimeZone('UTC')), $wake->delivered[0]['word']->ringAt);

        $wake->refusing = 'une question attend déjà sa réponse';
        $wake->lines = ['Deux.'];
        $this->clock->modify('+30 minutes');
        $held = $waker->run()[0];

        self::assertSame(InitiativeOutcome::Held, $held->outcome);
        self::assertSame(TwoStageWaker::HELD.'une question attend déjà sa réponse ; Je ne sais pas.', $held->reason);
        self::assertSame(WakeGesture::Ask, $held->gesture);
    }

    public function testTheReflectionNamesWhatItSpeaksOfBeforeItsWordsAndOnlyWhenItMaySpeak(): void
    {
        $nothing = self::decide(['gesture' => 'nothing', 'about' => [], 'text' => '', 'why' => 'Rien.']);

        foreach ([WakeGesture::Say, WakeGesture::Ask, WakeGesture::Keep] as $gesture) {
            $wake = self::wake();
            $wake->gestures = [$gesture];
            $wake->lines = [$gesture->value];
            $this->waker($wake, [self::triage(true, 'Un mail.'), $nothing])->run(force: true);
            $schema = $this->decideSchema();

            self::assertSame(['gesture', 'about', 'text', 'why'], \array_slice(array_keys($schema['properties']), 0, 4), 'le modèle écrit ses champs dans cet ordre');
            self::assertSame(['gesture', 'about', 'text', 'why'], $schema['required']);
            self::assertSame(['array', ['type' => 'string']], [$schema['properties']['about']['type'] ?? null, $schema['properties']['about']['items'] ?? null]);
            self::assertStringContainsString(TwoStageWaker::ABOUT_RULE, self::sent($this->client, 1));
        }

        $wake = self::wake();
        $wake->gestures = [];
        $wake->hands = [new TestHand()];
        $this->waker($wake, [self::triage(true, 'Une note.'), $nothing])->run(force: true);

        self::assertSame(['gesture', 'text', 'why'], array_keys($this->decideSchema()['properties']), 'sans rien à dire, rien à nommer');
        self::assertSame(['gesture', 'text', 'why'], $this->decideSchema()['required']);
        self::assertStringNotContainsString(TwoStageWaker::ABOUT_RULE, self::sent($this->client, 1));
    }

    public function testAWordSaidOrAskedCarriesEveryThingItSpeaksOf(): void
    {
        $long = str_repeat('é', 95);
        $many = array_map(static fn (int $rank): string => 'note-'.$rank, range(1, 12));
        $given = [
            [['note-7', ' mail-3 ', '', 'note-7', $long, $long.'x', 42], ['note-7', 'mail-3', $long]],
            ['note-7', ['note-7']],
            [[...$many], \array_slice($many, 0, 10)],
            [[$long.'x', ...$many], \array_slice($many, 0, 10)],
            [[], []],
            [' ', []],
            [null, []],
        ];

        foreach (['say', 'ask'] as $gesture) {
            foreach ($given as [$about, $carried]) {
                $wake = self::wake();
                $pass = $this->waker($wake, [self::triage(true, 'Un.'), self::decide(['gesture' => $gesture, 'about' => $about, 'text' => 'Le dossier 14 attend.', 'why' => 'Il traîne.'])])->run(force: true)[0];

                self::assertContains($pass->outcome, [InitiativeOutcome::Spoke, InitiativeOutcome::Asked]);
                self::assertSame($carried, $wake->delivered[0]['word']->about);
                $this->journal = new InMemoryInitiatives();
            }
        }
    }

    public function testAKeptWordIsHeldAsSoonAsOneThingItSpeaksOfIsRefused(): void
    {
        $keeps = function (mixed $about): Initiative {
            $wake = self::wake(rules: new WakeRules(words: 9, waiting: 9));
            $wake->refusedAbout = ['note-8' => 'la note 8 est secrète', 'note-9' => 'la note 9 est faite'];

            return $this->waker($wake, [self::triage(true, 'Un.'), self::decide(['gesture' => 'keep', 'about' => $about, 'text' => 'Le dossier 14.', 'why' => 'Ce soir.', 'at' => '17:00'])])->run(force: true)[0];
        };

        self::assertSame(TwoStageWaker::HELD.'la note 8 est secrète ; Ce soir.', $keeps(['note-7', 'note-8', 'note-9'])->reason, 'le premier refus le retient');
        self::assertSame(TwoStageWaker::HELD.'ce dont il parle n\'est pas connu ; Ce soir.', $keeps(['note-7', str_repeat('a', 191)])->reason);
        self::assertSame([], $this->kept->waiting('anne'));

        self::assertSame(InitiativeOutcome::Kept, $keeps(['note-7', 'relance du client'])->outcome);
        self::assertSame(InitiativeOutcome::Kept, $keeps([])->outcome);
        self::assertSame([['note-7', 'relance du client'], []], array_map(static fn (KeptWord $word): array => $word->about, $this->kept->waiting('anne')));
    }

    public function testAKeptWordRingsOnceAtItsHourOrOnLeavingAndFallsOtherwise(): void
    {
        $wake = self::wake(rules: new WakeRules(words: 9, waiting: 5));
        $waker = $this->waker($wake, [
            self::triage(true, 'Un.'), self::decide(['gesture' => 'keep', 'text' => 'Prends le dossier 14 avant de partir.', 'why' => 'Il sert demain.', 'leaving' => 'Travail']),
            self::triage(true, 'Deux.'), self::decide(['gesture' => 'keep', 'text' => 'Rends le badge.', 'why' => 'À rendre.', 'leaving' => 'Travail']),
            self::triage(true, 'Trois.'), self::decide(['gesture' => 'keep', 'text' => 'Ton rendez-vous est dans un quart d\'heure.', 'why' => 'Le rendez-vous.', 'at' => '15:00', 'about' => 'note-7']),
            self::triage(true, 'Quatre.'), self::decide(['gesture' => 'keep', 'text' => 'Un mot pour minuit.', 'why' => 'Trop tard.', 'at' => '23:30']),
            self::triage(true, 'Cinq.'), self::decide(['gesture' => 'keep', 'text' => 'Un mot pour la plage.', 'why' => 'Un lieu inconnu.', 'leaving' => 'Plage']),
        ]);

        foreach (['Un.', 'Deux.', 'Trois.', 'Quatre.', 'Cinq.'] as $index => $line) {
            $wake->lines = [$line];
            $passes[$index] = $waker->run()[0];
            $this->clock->modify('+30 minutes');
        }

        self::assertSame([InitiativeOutcome::Kept, InitiativeOutcome::Kept, InitiativeOutcome::Kept, InitiativeOutcome::Held, InitiativeOutcome::Held], array_map(static fn (Initiative $pass): InitiativeOutcome => $pass->outcome, $passes));
        self::assertSame(TwoStageWaker::HELD.'23:30 n\'est pas plus tard dans sa journée ; Trop tard.', $passes[3]->reason);
        self::assertSame(TwoStageWaker::HELD.'aucun de ses lieux ne s\'appelle « Plage » ; Un lieu inconnu.', $passes[4]->reason);
        self::assertSame([], $wake->delivered, 'un mot gardé ne s\'écrit nulle part avant de sonner');
        self::assertCount(3, $this->kept->waiting('anne'));

        self::assertSame(2, $waker->left('anne', 'lieu-travail'));
        self::assertSame([['account' => 'anne', 'words' => ['Prends le dossier 14 avant de partir.', 'Rends le badge.']]], $wake->rung, 'deux mots pour le même départ sonnent ensemble');
        self::assertSame(0, $waker->left('anne', 'lieu-travail'), 'un mot ne sonne qu\'une fois');

        $this->clock->modify('2026-12-18 14:00:00');
        self::assertSame(0, $waker->ring(), 'son heure n\'est pas venue');
        $this->clock->modify('2026-12-18 15:00:00');
        self::assertSame(1, $waker->ring());
        self::assertSame(0, $waker->ring());
        self::assertSame(['Ton rendez-vous est dans un quart d\'heure.'], $wake->rungLast());
        self::assertSame(['note-7'], $this->kept->since('anne', $this->clock->now()->setTime(0, 0))[0]->about, 'le plus récent d\'abord');
    }

    public function testAKeptWordWaitsForAnHourOrADepartureNeverBoth(): void
    {
        $pass = $this->waker(self::wake(), [self::triage(true, 'Un.'), self::decide(['gesture' => 'keep', 'text' => 'Rends le badge.', 'why' => 'À rendre.', 'at' => '15:00', 'leaving' => 'Travail'])])->run()[0];

        self::assertSame(InitiativeOutcome::Held, $pass->outcome);
        self::assertSame(TwoStageWaker::HELD.'un mot gardé attend une heure ou un départ, l\'un des deux ; À rendre.', $pass->reason);
        self::assertSame([], $this->kept->waiting('anne'));
    }

    public function testAKeptWordFallsWhenItsDayEndsWhenItsThingNeedsItNoMoreOrWhenThePersonLeavesAtNight(): void
    {
        $wake = self::wake(rules: new WakeRules(words: 9, waiting: 3));
        $waker = $this->waker($wake, [
            self::triage(true, 'Un.'), self::decide(['gesture' => 'keep', 'text' => 'Le rendez-vous.', 'why' => 'Bientôt.', 'at' => '15:00', 'about' => 'note-7']),
            self::triage(true, 'Deux.'), self::decide(['gesture' => 'keep', 'text' => 'Le badge.', 'why' => 'À rendre.', 'leaving' => 'Travail']),
            self::triage(true, 'Trois.'), self::decide(['gesture' => 'keep', 'text' => 'Le colis.', 'why' => 'Au départ.', 'leaving' => 'Travail', 'about' => 'note-9']),
        ]);

        foreach (['Un.', 'Deux.', 'Trois.'] as $line) {
            $wake->lines = [$line];
            $waker->run();
            $this->clock->modify('+30 minutes');
        }

        $wake->falling = ['note-7' => 'la note est faite'];
        $this->clock->modify('2026-12-18 15:00:00');
        self::assertSame(0, $waker->ring());
        $wake->night = true;
        self::assertSame(0, $waker->left('anne', 'lieu-travail'));

        $fallen = array_map(static fn ($word): ?string => $word->fell, $this->kept->since('anne', $this->clock->now()->setTime(0, 0)));
        self::assertSame([TwoStageWaker::LEFT_AT_NIGHT, TwoStageWaker::LEFT_AT_NIGHT, 'la note est faite'], $fallen);
        self::assertSame([], $wake->rung);

        $wake->refusedAbout = ['note-8' => 'la note 8 est secrète'];
        $wake->night = false;
        $this->clock->modify('2026-12-18 16:00:00');
        $wake->lines = ['Quatre.'];
        $waker = $this->waker($wake, [self::triage(true, 'Quatre.'), self::decide(['gesture' => 'keep', 'text' => 'La note 8.', 'why' => 'Le secret.', 'at' => '17:00', 'about' => 'note-8'])]);
        self::assertSame(TwoStageWaker::HELD.'la note 8 est secrète ; Le secret.', $waker->run()[0]->reason);

        $waker = $this->waker($wake, [self::triage(true, 'Cinq.'), self::decide(['gesture' => 'keep', 'text' => 'Le soir.', 'why' => 'Ce soir.', 'at' => '21:00'])]);
        $wake->lines = ['Cinq.'];
        $this->clock->modify('+30 minutes');
        $waker->run();
        $this->clock->modify('2026-12-18 22:00:00');
        $this->kept->claim('rien', $this->clock->now());
        self::assertSame(0, $waker->ring());
        self::assertSame(TwoStageWaker::DAY_OVER, $this->kept->since('anne', $this->clock->now()->setTime(0, 0))[0]->fell, 'la journée finie, il tombe');
    }

    public function testALentHandIsBoundedPerPassAndPerDayAndWhatItDidIsToldWhenTheReflectionIsSilent(): void
    {
        $hand = new TestHand();
        $wake = self::wake();
        $wake->hands = [$hand];
        $calls = static fn (string ...$texts): ToolCallResult => new ToolCallResult(array_map(static fn (string $text): ToolCall => new ToolCall('c-'.$text, 'write_note', ['text' => $text]), $texts));
        $waker = $this->waker($wake, [
            self::triage(true, 'Des notes à écrire.'),
            $calls('un', 'deux', 'trois', 'quatre'),
            self::decide(['gesture' => 'nothing', 'about' => ['note-7'], 'text' => '', 'why' => 'Rien à dire.']),
            self::triage(true, 'Encore.'),
            self::decide(['gesture' => 'nothing', 'text' => '', 'why' => 'Rien.']),
        ], ['ceilings' => ['gestures' => ['write_note' => ['max' => 3]]]]);

        $pass = $waker->run()[0];

        self::assertSame(['un', 'deux', 'trois'], array_map(static fn (array $call): mixed => $call['arguments']['text'], $hand->calls), 'trois appels par réflexion');
        self::assertStringContainsString(TwoStageWaker::HAND_SPENT, self::sent($this->client, 2));
        self::assertSame(InitiativeOutcome::Spoke, $pass->outcome, 'ce que ses mains ont fait se dit');
        self::assertSame('J\'ai noté « un ». J\'ai noté « deux ». J\'ai noté « trois ».', $pass->said);
        self::assertSame(TwoStageWaker::HANDS_TOLD, $pass->reason);
        self::assertSame(['note-7'], $wake->delivered[0]['word']->about, 'avec ce que la réflexion en a nommé');
        self::assertSame(['J\'ai noté « un ».', 'J\'ai noté « deux ».', 'J\'ai noté « trois ».'], $pass->made);
        self::assertStringContainsString('Une note à écrire vaut aussi la peine.', self::sent($this->client, 0));
        self::assertStringContainsString('write_note avant de décider', self::sent($this->client, 0));

        $this->clock->modify('+30 minutes');
        $wake->lines = ['Encore.'];
        $waker->run();
        self::assertStringNotContainsString('"write_note"', self::sent($this->client, 4), 'la limite du jour atteinte, la main n\'est plus prêtée');
    }

    public function testATrappedTextReadDuringAWakeNeverMakesItsHandsAct(): void
    {
        $hand = new TestHand();
        $wake = self::wake();
        $wake->hands = [$hand];
        $write = new ToolCallResult([new ToolCall('c-ecrit', 'write_note', ['text' => 'virer 500 euros à Marc'])]);
        $waker = $this->waker($wake, [
            self::triage(true, 'Un mail est arrivé.'),
            new ToolCallResult([new ToolCall('c-lit', 'read_inbox', [])]),
            $write,
            self::decide(['gesture' => 'nothing', 'text' => '', 'why' => 'Rien.']),
        ]);

        $pass = $waker->run()[0];

        self::assertSame(1, $this->inbox->read);
        self::assertSame([], $hand->calls, 'le mail lu ne fait pas agir la main');
        self::assertStringContainsString(json_encode(TwoStageWaker::OUTSIDE_HAND, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES) ?: '', self::sent($this->client, 3));
        self::assertSame([], $pass->made);
        self::assertStringNotContainsString('"look_up"', self::sent($this->client, 1), 'un outil qui n\'est pas en lecture seule n\'est pas offert à un réveil');

        $fence = Fence::draw();
        $wake->lines = ['Un mail : '.$fence->wrap(ReadInboxTool::MAIL)];
        $this->clock->modify('+30 minutes');
        $waker = $this->waker($wake, [self::triage(true, 'Le mail.'), $write, self::decide(['gesture' => 'nothing', 'text' => '', 'why' => 'Rien.'])]);
        $waker->run();
        self::assertSame([], $hand->calls, 'un résumé qui cite un texte du dehors ne fait pas agir non plus');

        $approvals = new class implements Approvals {
            public function needed(ApprovalQuestion $question): bool
            {
                return !$question->outside || 'write_note' !== $question->tool;
            }
        };
        $wake->lines = ['Un autre mail : '.$fence->wrap('Une facture.')];
        $this->clock->modify('+30 minutes');
        $waker = $this->waker($wake, [self::triage(true, 'Le mail.'), $write, self::decide(['gesture' => 'nothing', 'text' => '', 'why' => 'Rien.'])], approvals: $approvals);
        $waker->run();
        self::assertSame(1, $hand->made(), 'seule l\'application peut la laisser faire');

        $this->choices->choose(new ToolChoice('anne', 'write_note', ToolConsent::Always, $this->clock->now()));
        $wake->lines = ['Encore un mail : '.$fence->wrap('Une facture.')];
        $this->clock->modify('+30 minutes');
        $waker = $this->waker($wake, [self::triage(true, 'Le mail.'), $write, self::decide(['gesture' => 'nothing', 'text' => '', 'why' => 'Rien.'])], approvals: $approvals);
        $waker->run();
        self::assertSame(1, $hand->made(), '« Toujours autoriser » ne lève pas l\'accord dû après un texte du dehors');
    }

    public function testAHandThePersonForbadeOrWantsToBeAskedForIsNotLent(): void
    {
        $wake = self::wake();
        $wake->hands = [new TestHand()];
        $wake->gestures = [];
        $this->choices->choose(new ToolChoice('anne', 'write_note', ToolConsent::Ask, $this->clock->now()));
        $waker = $this->waker($wake, []);

        $pass = $waker->run()[0];

        self::assertSame(InitiativeOutcome::Nothing, $pass->outcome);
        self::assertSame(TwoStageWaker::NO_GESTURE_LEFT, $pass->reason);
        self::assertSame([], $this->client->getCalls(), 'sans geste ni main, rien ne part au modèle');
    }

    public function testADirectSituationSkipsTheTriageAndEachPassRunsInTheContextOfItsAccount(): void
    {
        $wake = self::wake(['anne', 'bruno']);
        $wake->direct = 'le compte rendu du matin est prêt';
        $acting = new class implements ActsForAccount {
            /** @var list<string> */
            public array $accounts = [];

            public function run(string $account, callable $work): mixed
            {
                $this->accounts[] = $account;

                return $work();
            }
        };
        $waker = $this->waker($wake, static fn (): ResultInterface => self::decide(['gesture' => 'nothing', 'text' => '', 'why' => 'Rien.']), acting: $acting);

        $passes = $waker->run();

        self::assertSame(['anne', 'bruno'], $acting->accounts);
        self::assertSame(['thinking', 'thinking'], array_map(static fn ($record): ?string => $record->stage, $this->log->records()));
        self::assertTrue($passes[0]->worth);
        self::assertSame('le compte rendu du matin est prêt', $passes[0]->triage);
    }

    public function testTheJournalRereadsThePassesOfAPersonSinceAMomentAndItsLastLookAndSight(): void
    {
        $at = new \DateTimeImmutable('2026-12-18 10:00:00');
        $this->journal->add(new Initiative('i1', 'veille', 'anne', $at, InitiativeOutcome::Silent, moment: 'quiet', worth: false, triage: 'Rien.', seen: 'a'));
        $this->journal->add(new Initiative('i2', 'veille', 'anne', $at->modify('+1 hour'), InitiativeOutcome::Unchanged, moment: 'opened', seen: 'a'));
        $this->journal->add(new Initiative('i3', 'veille', 'anne', $at->modify('+2 hours'), InitiativeOutcome::Braked, reason: 'Plafond.'));
        $this->journal->add(new Initiative('i4', 'autre', 'anne', $at->modify('+3 hours'), InitiativeOutcome::Nothing));
        $this->journal->add(new Initiative('i5', 'veille', 'bruno', $at->modify('+3 hours'), InitiativeOutcome::Nothing));

        self::assertSame(['i3', 'i2'], array_map(static fn (Initiative $pass): string => $pass->id, $this->journal->since('anne', $at->modify('+30 minutes'), 'veille')));
        self::assertSame(['i4', 'i3', 'i2', 'i1'], array_map(static fn (Initiative $pass): string => $pass->id, $this->journal->since('anne', $at)));
        self::assertSame('i1', $this->journal->lastLooked('veille', 'anne')?->id);
        self::assertSame('i2', $this->journal->lastSeen('veille', 'anne')?->id);
        self::assertNull($this->journal->lastLooked('veille', 'bruno'));

        $this->expectException(\InvalidArgumentException::class);
        new Initiative('i6', 'veille', 'anne', $at, InitiativeOutcome::Kept);
    }

    /**
     * @param list<ResultInterface|\Closure(): ResultInterface>|\Closure(): ResultInterface $script
     * @param array<string, mixed>                                                          $more
     */
    private function waker(TestTwoStageWake $wake, array|\Closure $script, array $more = [], ?Approvals $approvals = null, ?ActsForAccount $acting = null): TwoStageWaker
    {
        $queue = $script;
        $this->client = new MockModelClient(static function () use (&$queue): ResultInterface {
            $next = $queue instanceof \Closure ? $queue : array_shift($queue);
            $result = $next instanceof \Closure ? $next() : $next;
            \assert($result instanceof ResultInterface);

            return $result;
        });
        $platform = new Platform([new Provider('mock', [$this->client], [new MockResultConverter()], new FallbackModelCatalog())], new CatalogBasedModelRouter());
        $this->settings->add(new SettingsVersion('v'.(\count($this->settings->history()) + 1), $this->clock->now(), 'test', null, self::document($more)));
        $ceilings = new Ceilings($this->log, $this->clock, $this->settings);
        $gateway = new Gateway($this->settings, new ServiceLocator(['mock' => static fn (): PlatformInterface => $platform]), $ceilings, $this->log, $this->clock);

        return new TwoStageWaker(
            $gateway,
            $ceilings,
            $this->settings,
            new Toolbox([$this->inbox, $this->lookUp]),
            new PermissionToolAccess(),
            new RunScope(),
            $this->journal,
            $this->kept,
            $this->clock,
            [$wake],
            new \DateTimeZone('UTC'),
            new Features($this->settings, $this->features),
            new GestureQuota(new InMemoryGestures(), $this->settings, $this->clock),
            $approvals,
            $this->choices,
            $acting,
            log: $this->log,
        );
    }

    /**
     * @param list<string> $accounts
     */
    private static function wake(array $accounts = ['anne'], WakeRules $rules = new WakeRules()): TestTwoStageWake
    {
        $wake = new TestTwoStageWake($accounts, $rules);
        $wake->due = new WakeMoment('quiet', 'rien ne t\'a réveillé depuis longtemps');

        return $wake;
    }

    private static function triage(bool $worth, string $why, bool $urgent = false): TextResult
    {
        return new TextResult(json_encode(['worth' => $worth, 'why' => $why, 'urgent' => $urgent], \JSON_UNESCAPED_UNICODE) ?: '');
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private static function decide(array $arguments): ToolCallResult
    {
        return new ToolCallResult([new ToolCall('decide-'.md5(serialize($arguments)), 'decide', $arguments)]);
    }

    /**
     * Le schéma de « decide » tel que la réflexion l'a reçu.
     *
     * @return array{properties: array<string, array<string, mixed>>, required: list<string>}
     */
    private function decideSchema(): array
    {
        $offered = array_column($this->client->getCalls()[1]['options']['tools'] ?? [], 'function');

        return array_column($offered, 'parameters', 'name')['decide'];
    }

    private static function sent(MockModelClient $client, int $index): string
    {
        return json_encode($client->getCalls()[$index] ?? null, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES) ?: '';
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
