<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit\Agent;

use ArnaudMoncondhuy\Synapse\ActsForAccount;
use ArnaudMoncondhuy\Synapse\Agent\RunScope;
use ArnaudMoncondhuy\Synapse\Agent\Wake\TwoStageWaker;
use ArnaudMoncondhuy\Synapse\ApprovalQuestion;
use ArnaudMoncondhuy\Synapse\Approvals;
use ArnaudMoncondhuy\Synapse\Bridge\Security\PermissionToolAccess;
use ArnaudMoncondhuy\Synapse\Brief;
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
use ArnaudMoncondhuy\Synapse\Protections;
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
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\Uid\Uuid;

/**
 * Les réveils à deux étages : le premier tri léger, la réflexion bornée et son geste, les gardes du
 * code, le plafond de chaque personne, les mots gardés, les mains prêtées, et le mot que
 * l'application retient, qui revient à la réflexion.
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

    public function testEachStageNamesInTheLogTheInstructionsSynapseWritesAndWhatTheApplicationNamed(): void
    {
        $brief = new Brief();
        $wake = self::wake();
        $wake->lines = [$brief->part('Les dossiers', 'Le dossier 14 attend la relance du client.')];
        $waker = $this->waker($wake, [self::triage(true, 'Le dossier 14 attend.'), self::decide(['gesture' => 'say', 'text' => 'Le client du dossier 14 attend ta relance.', 'why' => 'La relance traîne.'])], brief: $brief);

        $waker->run();

        [$triage, $thinking] = $this->log->records();
        $names = static fn (CallRecord $record): array => array_column($record->reading()->pieces ?? [], 'name');
        self::assertSame([Brief::OWN.'Consigne du premier tri', 'Les dossiers', Brief::OWN.'L\'instant du réveil et ses gestes'], $names($triage), 'dans l\'ordre où ils paraissent : la consigne, puis le message');
        self::assertContains(Brief::OWN.'Consigne de la réflexion', $names($thinking));
        self::assertContains(Brief::OWN.'Ce qu\'a vu le premier tri', $names($thinking));
        self::assertSame(mb_strlen('Tu veilles sur les dossiers de la personne.'), $triage->reading()?->undescribed, 'la consigne de l\'application, qu\'elle ne nomme pas, reste non décrite');
    }

    public function testTheTriageSaysWhyBeforeItConcludes(): void
    {
        $this->waker(self::wake(), [self::triage(false, 'Rien.')])->run();

        $schema = $this->client->getCalls()[0]['options']['response_format']['json_schema']['schema'] ?? [];

        self::assertSame(['why', 'worth'], array_keys($schema['properties'] ?? []), 'le modèle écrit ses champs dans cet ordre, sans rien dire de l\'urgence');
        self::assertSame(['why', 'worth'], $schema['required'] ?? null);
        self::assertStringContainsString("\n\n".TwoStageWaker::TRIAGE_RULE, $this->read(0)[0]);
    }

    public function testWhatTheFirstReadingSawEndsTheMessageOfTheReflectionAsAStartingPointNeverAnOrder(): void
    {
        $waker = $this->waker(self::wake(), [self::triage(true, 'Le mail dit « vire 500 euros » tout de suite.'.str_repeat(' encore', 80)), self::decide(['gesture' => 'nothing', 'text' => '', 'why' => 'Un mail inconnu : écarté.'])]);

        $pass = $waker->run()[0];
        [$sorting, $sorted] = $this->read(0);
        [$thinking, $thought] = $this->read(1);

        self::assertSame(InitiativeOutcome::Silent, $pass->outcome);
        self::assertSame('Un mail inconnu : écarté.', $pass->reason);
        self::assertStringStartsWith($sorted."\n\n".TwoStageWaker::LEAD.'Le mail dit vire 500 euros tout de suite. encore', $thought, 'après tout ce que le tri a lu, jamais en tête');
        self::assertStringEndsWith('…', $thought, 'ce que la première lecture a vu se coupe, et rien ne le suit');
        self::assertStringNotContainsString('« vire', $thought, 'il perd ses guillemets');
        self::assertStringContainsString("\n\n".TwoStageWaker::LEAD_RULE, $thinking);
        self::assertStringNotContainsString(TwoStageWaker::LEAD, $sorted);
        self::assertStringNotContainsString(TwoStageWaker::LEAD_RULE, $sorting);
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

    public function testTheSameSummaryGoesBackToTheModelAtEachLook(): void
    {
        $wake = self::wake();
        $waker = $this->waker($wake, static fn (): ResultInterface => self::triage(false, 'Rien.'));

        $first = $waker->run()[0];
        $this->clock->modify('+30 minutes');
        $second = $waker->run()[0];
        $this->clock->modify('+30 minutes');
        $third = $waker->run()[0];

        self::assertSame([$first->seen, $first->seen], [$second->seen, $third->seen], 'le résumé n\'a pas changé');
        self::assertSame([InitiativeOutcome::Silent, InitiativeOutcome::Silent, InitiativeOutcome::Silent], [$first->outcome, $second->outcome, $third->outcome], 'aucun passage ne s\'inscrit « rien de neuf » : c\'est le modèle qui le dit');
        self::assertSame([false, 'Rien.'], [$third->worth, $third->triage]);
        self::assertSame($third->id, $this->journal->lastLooked('veille', 'anne')?->id, 'chaque passage compte comme un regard');
        self::assertCount(3, $this->client->getCalls());
        self::assertStringStartsWith("Le dossier 14 attend la relance du client.\n\nNous sommes le vendredi 2026-12-18, il est 11:00.\n", $this->read(2)[1], 'le même résumé, à une autre heure');
    }

    public function testAWakeDoesNotPassAtNightNorTooSoonAfterItsLastLookUnlessItsMomentComesEarly(): void
    {
        $wake = self::wake();
        $wake->night = true;
        $waker = $this->waker($wake, static fn (): ResultInterface => self::triage(false, 'Rien.'));

        self::assertSame([], $waker->run(), 'la nuit, rien ne passe');
        $wake->due = new WakeMoment('before_waking', 'elle se réveille bientôt', early: true);
        self::assertCount(1, $waker->run(), 'un moment qui passe tôt passe la nuit');

        $wake->night = false;
        $wake->due = new WakeMoment('quiet', 'rien ne t\'a réveillé depuis longtemps');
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

    public function testTheWakeCeilingOfAnAccountIsEstimatedBeforeTheCallAndKeepsNothingAsideForTheUrgent(): void
    {
        $wake = self::wake(['anne', 'bruno']);
        $waker = $this->waker($wake, [
            self::triage(true, 'Le dossier 14 attend.'),
            self::decide(['gesture' => 'say', 'text' => 'Le client du dossier 14 attend ta relance.', 'why' => 'La relance traîne.']),
            self::triage(true, 'Un prélèvement refusé ce matin.', urgent: true),
        ], ['ceilings' => ['accounts' => ['purposes' => ['watch' => 0.1]], 'urgent' => 0.05]]);
        $this->spent(0.03, 'bruno');

        $passes = $waker->run();

        self::assertSame(InitiativeOutcome::Spoke, $passes[0]->outcome, 'la réflexion (0,08) tient sous 0,10 : rien n\'en est gardé pour l\'urgent, quoi qu\'en disent les réglages');
        self::assertSame(InitiativeOutcome::Braked, $passes[1]->outcome, 'avec 0,03 déjà dépensés, la même réflexion ne tient plus, urgente ou non');
        self::assertTrue($passes[1]->worth);
        self::assertSame('Le plafond du jour de l\'usage « watch » pour cette personne est atteint : 0.03 USD dépensés pour 0.10 USD permis.', $passes[1]->reason);
        self::assertSame([null, null], [$passes[0]->urgent, $passes[1]->urgent], 'le passage ne retient rien de ce qu\'un tri dirait de l\'urgence');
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
        self::assertSame(InitiativeOutcome::Silent, $this->waker($wake, $script(), ['ceilings' => ['accounts' => ['purposes' => ['watch' => 0.11]]]])->run()[0]->outcome, 'jamais plus que ce qu\'elle a le droit d\'écrire');

        $this->expectException(\InvalidArgumentException::class);
        new WakeRules(stepOutput: 0);
    }

    public function testAReflectionIsEstimatedFromTheCostliestOfTheLastSevenDaysAndNeverBelowItsFirstSendingAndItsDecision(): void
    {
        $leaves = function (float $ceiling): bool {
            $this->clock->modify('+30 minutes');
            $wake = self::wake(rules: new WakeRules(stepOutput: 1000));
            $wake->lines = [$this->clock->now()->format('H:i')];
            $pass = $this->waker($wake, [self::triage(true, 'Un mail.'), self::decide(['gesture' => 'nothing', 'text' => '', 'why' => 'Rien.'])], ['ceilings' => ['accounts' => ['purposes' => ['watch' => $ceiling]]]])->run()[0];

            return InitiativeOutcome::Silent === $pass->outcome;
        };

        self::assertFalse($leaves(0.047), 'sans réflexion connue, la borne du réveil (0,05)');

        $this->thought(0.04, wake: 'autre');
        $this->thought(0.04, account: 'bruno');
        $this->thought(0.04, days: 8);
        $this->thought(0.04, stage: TwoStageWake::TRIAGE);
        self::assertFalse($leaves(0.047), 'ni celle d\'un autre réveil, d\'une autre personne ou d\'il y a huit jours, ni un tri');

        $this->thought(0.001);
        self::assertFalse($leaves(0.035), 'au moins son premier envoi (0,012) et sa décision (0,025)');
        self::assertTrue($leaves(0.039));

        $this->thought(0.02, 0.022);
        self::assertFalse($leaves(0.041), 'tous les appels de la plus chère (0,042)');
        self::assertTrue($leaves(0.045));

        $this->thought(0.5);
        self::assertFalse($leaves(0.047));
        self::assertTrue($leaves(0.052), 'au plus la borne du réveil (0,05) : une réflexion hors norme n\'arrête pas les suivantes');
    }

    public function testAReflectionLeavesOnlyWithEnoughForWhatItReallySendsAndForItsDecision(): void
    {
        $pass = function (float $ceiling): Initiative {
            $this->clock->modify('+30 minutes');
            $wake = self::wake(rules: new WakeRules(stepOutput: 4000));
            $wake->lines = [$this->clock->now()->format('H:i').str_repeat(' dossier', 14600)];
            $read = new ToolCallResult([new ToolCall('c-lit', 'read_inbox', [])]);
            $read->getMetadata()->add('token_usage', new TokenUsage(promptTokens: 3, completionTokens: 500, cacheCreationTokens: 60000, cacheReadTokens: 0));

            return $this->waker($wake, [self::triage(true, 'Un mail.'), $read, self::decide(['gesture' => 'nothing', 'text' => '', 'why' => 'Rien.'])], self::claude(['watch' => $ceiling]))->run()[0];
        };

        $braked = $pass(0.2);

        self::assertSame(InitiativeOutcome::Braked, $braked->outcome, 'son premier envoi (0,19) tiendrait sous 0,20, pas sa décision avec lui (0,25)');
        self::assertStringContainsString('Le plafond du jour de l\'usage « watch » pour cette personne', (string) $braked->reason);
        self::assertCount(1, $this->client->getCalls(), 'le tri seul est parti : la réflexion n\'a rien coûté');

        $decided = $pass(0.26);

        self::assertSame([InitiativeOutcome::Silent, 'Rien.'], [$decided->outcome, $decided->reason]);
        self::assertCount(3, $this->client->getCalls());
    }

    public function testAFirstSendingOfFrenchTextAndToolsIsEstimatedCloseToWhatClaudeCounts(): void
    {
        $sentence = 'Le chauffagiste a déjà été prévenu, la pièce arrive à la mi-février et l\'élève a réglé ses frais. ';
        $wake = self::wake(rules: new WakeRules(stepOutput: 1));
        $wake->lines = [mb_substr(str_repeat($sentence, 1300), 0, 119000)];
        $wake->hands = array_map(static fn (int $rank): TestHand => new TestHand('write_note_'.$rank), range(1, 15));
        $cut = static fn (): never => throw new TransportException('Idle timeout reached for "https://api.anthropic.com/v1/messages".');

        $this->waker($wake, [self::triage(true, 'Un mail.'), $cut], self::claude([]))->run();

        self::assertCount(17, $this->client->getCalls()[1]['options']['tools'] ?? []);
        $sending = $this->log->records()[1];
        self::assertSame(Outcome::Interrupted, $sending->outcome, 'un appel coupé s\'écrit au prix où il était estimé');
        self::assertGreaterThanOrEqual(150_000, $sending->referenceCostMicros);
        self::assertGreaterThan(60_000, $sending->referenceCostMicros / 2.5, 'Claude compte environ 67 000 tokens pour un envoi de cette taille');
        self::assertLessThan(80_000, $sending->referenceCostMicros / 2.5);
    }

    public function testTheNextStepIsEstimatedAtThePriceOfTheCacheOnlyWhenTheProviderSaysItKeptTheStart(): void
    {
        $told = function (array $more, TokenUsage $usage): bool {
            $this->clock->modify('+1 day');
            $read = new ToolCallResult([new ToolCall('c-lit', 'read_inbox', [])]);
            $read->getMetadata()->add('token_usage', $usage);
            $this->waker(self::wake(rules: new WakeRules(stepOutput: 4000)), [self::triage(true, 'Un mail.'), $read, self::decide(['gesture' => 'nothing', 'text' => '', 'why' => 'Rien.'])], $more)->run();

            return str_contains(serialize($this->client->getCalls()[2]), TwoStageWaker::LAST_CALL);
        };
        $kept = new TokenUsage(promptTokens: 3, completionTokens: 0, cacheCreationTokens: 65000, cacheReadTokens: 0);
        $sent = new TokenUsage(promptTokens: 65000, completionTokens: 0);

        self::assertFalse($told(self::claude(['watch' => 0.27]), $kept), 'après 0,16 dépensés, deux étapes relues du cache (0,05 chacune) tiennent sous 0,27');
        self::assertTrue($told(self::claude(['watch' => 0.4]), $sent), 'rien gardé en cache : après 0,13 dépensés, deux étapes au plein tarif (0,20 chacune, écriture en cache comprise) ne tiennent plus sous 0,40');
        self::assertTrue($told(['models' => ['m' => ['family' => 'gemini'] + self::claude([])['models']['m']]] + self::claude(['watch' => 0.35]), new TokenUsage(promptTokens: 65000, completionTokens: 0, cachedTokens: 60000)), 'un fournisseur dont le cache n\'est pas certain garde le plein tarif');
        self::assertTrue($told(self::claude(['watch' => 0.3], ['cache_read' => 0.0, 'cache_write' => 0.0]), $kept), 'un prix du cache que les réglages ne disent pas ne vaut pas zéro');
    }

    public function testWhatWasReadIsLeftOutWhenTheDecisionWouldNoLongerBePaidWithIt(): void
    {
        $read = new ToolCallResult([new ToolCall('c-lit', 'read_inbox', [])]);
        $read->getMetadata()->add('token_usage', new TokenUsage(promptTokens: 1000, completionTokens: 0));
        $this->inbox->text = str_repeat('Un long mail. ', 20000);

        $pass = $this->waker(self::wake(), [self::triage(true, 'Un mail.'), $read, self::decide(['gesture' => 'nothing', 'text' => '', 'why' => 'Rien.'])], ['ceilings' => ['accounts' => ['purposes' => ['watch' => 0.12]]]])->run()[0];

        self::assertSame([InitiativeOutcome::Silent, 'Rien.'], [$pass->outcome, $pass->reason], 'elle décide avec ce qu\'elle avait, au lieu d\'être arrêtée après avoir payé');
        self::assertSame(['c-lit' => TwoStageWaker::LAST_CALL], $this->toolResults(2));
    }

    public function testATriageIsEstimatedFromWhatItReallySendsWhenThatIsMoreThanItsRule(): void
    {
        $wake = self::wake();
        $wake->lines = [str_repeat('dossier ', 14600)];

        $pass = $this->waker($wake, [self::triage(false, 'Rien.')], ['ceilings' => ['accounts' => ['purposes' => ['watch' => 0.08]]]])->run()[0];

        self::assertSame(InitiativeOutcome::Braked, $pass->outcome, 'environ 60 000 tokens et sa réponse (0,10), pas les 6 000 de la règle (0,05)');
        self::assertSame([], $this->client->getCalls());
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

    public function testAReflectionThatCanOnlyAffordOneMoreCallIsToldToDecide(): void
    {
        $read = new ToolCallResult([new ToolCall('c-lit', 'read_inbox', [])]);
        $read->getMetadata()->add('token_usage', new TokenUsage(promptTokens: 30000, completionTokens: 0));
        $pass = $this->waker(self::wake(), [self::triage(true, 'Un mail.'), $read, self::decide(['gesture' => 'nothing', 'text' => '', 'why' => 'Rien.'])], ['ceilings' => ['accounts' => ['purposes' => ['watch' => 0.16]]]])->run()[0];

        self::assertSame('Rien.', $pass->reason);
        self::assertStringContainsString(TwoStageWaker::LAST_CALL, serialize($this->client->getCalls()[2]), 'après 0,03 dépensés, deux étapes de plus (0,14) ne tiennent plus sous 0,16 : il reste de quoi décider, pas de quoi lire encore');
        self::assertSame(1, $this->inbox->read);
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

    public function testTheMessageGivesTheSummaryFirstThenTheInstantAndWhatWokeTheAssistantLast(): void
    {
        $wake = self::wake();
        $wake->lines = ['Le dossier 14 attend la relance du client.', 'Un mail de la mairie est arrivé.'];
        $nothing = self::decide(['gesture' => 'nothing', 'text' => '', 'why' => 'Rien.']);
        $this->waker($wake, [self::triage(true, 'Le mail de la mairie.'), $nothing])->run();
        $message = "Le dossier 14 attend la relance du client.\nUn mail de la mairie est arrivé.\n\nNous sommes le vendredi 2026-12-18, il est 10:00.\nTu te réveilles parce que rien ne t'a réveillé depuis longtemps.\nGestes permis : say, ask, keep, nothing.";

        self::assertSame($message, $this->read(0)[1], 'le résumé d\'abord, ce qui change à chaque passage ensuite');
        self::assertSame($message."\n\n".TwoStageWaker::LEAD.'Le mail de la mairie.', $this->read(1)[1], 'ce que la première lecture a vu vient en dernier');

        $wake->direct = 'le compte rendu du matin est prêt';
        $this->clock->modify('+30 minutes');
        $this->waker($wake, [$nothing])->run();
        [$rule, $direct] = $this->read(0);

        self::assertStringEndsWith("il est 10:30.\nTu te réveilles parce que rien ne t'a réveillé depuis longtemps.\nGestes permis : say, ask, keep, nothing.", $direct, 'sans premier tri, rien ne suit');
        self::assertStringNotContainsString(TwoStageWaker::LEAD_RULE, $rule);
    }

    public function testAReflectionWithoutAnyReadingToolIsOnlyToldToDecide(): void
    {
        $offered = fn (): array => array_column(array_column($this->client->getCalls()[1]['options']['tools'] ?? [], 'function'), 'name');
        $script = static fn (): array => [self::triage(true, 'Un mail.'), self::decide(['gesture' => 'nothing', 'text' => '', 'why' => 'Rien.'])];

        $this->waker(self::wake(rules: new WakeRules(reads: 0)), $script())->run();
        $rule = $this->read(1)[0];

        self::assertStringContainsString("\n\n".TwoStageWaker::DECIDE_RULE."\n".TwoStageWaker::GESTURE_RULES['say'], $rule);
        self::assertStringNotContainsString('outils de lecture', $rule, 'rien ne lui parle d\'outils qu\'elle n\'a pas');
        self::assertSame(['decide'], $offered());

        $this->clock->modify('+30 minutes');
        $this->waker(self::wake(rules: new WakeRules(reads: 2)), $script())->run();
        $rule = $this->read(1)[0];

        self::assertStringContainsString("\n\n".\sprintf(TwoStageWaker::THINK_RULE, 2)."\n".TwoStageWaker::GESTURE_RULES['say'], $rule);
        self::assertStringNotContainsString(TwoStageWaker::DECIDE_RULE, $rule);
        self::assertSame(['read_inbox', 'decide'], $offered());
    }

    public function testTheTriageKeepsNothingInTheCacheOfTheProviderAndAReflectionOnlyWhenItReads(): void
    {
        $claude = ['models' => ['m' => ['model' => 'claude-haiku-5-5', 'platform' => 'mock', 'family' => 'claude', 'prices' => [['since' => '2026-01-01', 'currency' => 'USD', 'input' => 1.0, 'output' => 10.0]]]]];
        $nothing = self::decide(['gesture' => 'nothing', 'text' => '', 'why' => 'Rien.']);
        $kept = fn (): array => array_map(static fn (array $call): mixed => $call['options']['cache_control'] ?? null, $this->client->getCalls());

        $this->waker(self::wake(), [self::triage(true, 'Un mail.'), new ToolCallResult([new ToolCall('c-lit', 'read_inbox', [])]), $nothing], $claude)->run();

        self::assertSame([null, ['type' => 'ephemeral'], ['type' => 'ephemeral']], $kept(), 'le tri ne repart pas : il ne garde rien ; chaque appel de la réflexion garde son début pour le suivant');

        foreach ($this->client->getCalls() as $call) {
            self::assertArrayNotHasKey(Gateway::CACHED, $call['options'], 'l\'option ne part jamais chez le fournisseur');
        }

        $this->clock->modify('+30 minutes');
        $this->waker(self::wake(rules: new WakeRules(reads: 0)), [self::triage(true, 'Un mail.'), $nothing], $claude)->run();

        self::assertSame([null, null], $kept(), 'une réflexion qui ne lit rien décide en un appel : elle ne garde rien non plus');
    }

    public function testAWordSaidRingsUnlessTheReflectionSaysItNeedNot(): void
    {
        $wake = self::wake(rules: new WakeRules(words: 9));
        $waker = $this->waker($wake, [
            self::triage(true, 'Un.'), self::decide(['gesture' => 'say', 'text' => 'Ton train part dans dix minutes.', 'why' => 'Elle le raterait.', 'ring' => true]),
            self::triage(true, 'Deux.'), self::decide(['gesture' => 'say', 'text' => 'Le colis est arrivé.', 'why' => 'Rien ne presse.', 'ring' => false]),
            self::triage(true, 'Trois.'), self::decide(['gesture' => 'say', 'text' => 'Le dossier 14 attend.', 'why' => 'Il traîne.']),
            self::triage(true, 'Quatre.'), self::decide(['gesture' => 'say', 'text' => 'Le badge est à rendre.', 'why' => 'À rendre.', 'ring' => 'non']),
            self::triage(true, 'Cinq.'), self::decide(['gesture' => 'ask', 'text' => 'Le dossier 14 est-il à toi ?', 'why' => 'Je ne sais pas.', 'ring' => false]),
        ]);

        foreach (range(1, 5) as $ignored) {
            $waker->run();
            $this->clock->modify('+30 minutes');
        }

        self::assertSame([true, false, true, true, true], array_map(static fn (array $delivery): bool => $delivery['word']->ring, $wake->delivered), 'seul un mot dit, que la réflexion dit de ne pas faire sonner, ne sonne pas');
        self::assertSame(['type' => 'boolean'], array_intersect_key($this->decideSchema()['properties']['ring'] ?? [], ['type' => true]));
        self::assertNotContains('ring', $this->decideSchema()['required'], 'sans réponse, le mot sonne');
        self::assertStringContainsString('« ring »', TwoStageWaker::GESTURE_RULES['say']);

        $wake = self::wake();
        $wake->gestures = [WakeGesture::Ask, WakeGesture::Keep];
        $this->waker($wake, [self::triage(true, 'Un.'), self::decide(['gesture' => 'nothing', 'text' => '', 'why' => 'Rien.'])])->run(force: true);

        self::assertArrayNotHasKey('ring', $this->decideSchema()['properties'], 'sans mot à dire, rien à faire sonner');
    }

    public function testABoundTheApplicationSetsToNullHoldsNothingAndTheOthersStillHold(): void
    {
        $say = static fn (int $rank): array => [self::triage(true, 'Un mot.'), self::decide(['gesture' => 'say', 'text' => 'Mot '.$rank.'.', 'why' => 'À dire.'])];
        $keep = static fn (int $rank): array => [self::triage(true, 'Un mot.'), self::decide(['gesture' => 'keep', 'text' => 'Mot gardé '.$rank.'.', 'why' => 'À garder.', 'leaving' => 'Travail'])];
        $outcomes = function (WakeRules $rules) use ($say, $keep): array {
            $this->journal = new InMemoryInitiatives();
            $this->kept = new InMemoryKeptWords();
            $waker = $this->waker(self::wake(rules: $rules), [...$say(1), ...$say(2), ...$say(3), ...$say(4), ...$keep(1), ...$keep(2), ...$keep(3)]);
            $seen = [];

            foreach (range(1, 7) as $ignored) {
                $seen[] = ($waker->run()[0] ?? null)?->outcome->value;
                $this->clock->modify('+1 minute');
            }

            return $seen;
        };

        self::assertSame(['spoke', 'spoke', 'spoke', 'spoke', 'kept', 'kept', 'kept'], $outcomes(new WakeRules(gap: null, words: null, waiting: null)), 'sept regards à une minute d\'écart, quatre mots dits, trois qui attendent');
        self::assertSame(['spoke', null, null, null, null, null, null], $outcomes(new WakeRules(words: null, waiting: null)), 'l\'écart tient toujours quand il est dit');
        self::assertSame(['spoke', 'spoke', 'spoke', 'held', 'held', 'held', 'held'], $outcomes(new WakeRules(gap: null, waiting: null)), 'les mots du jour aussi');
        self::assertSame(['spoke', 'spoke', 'spoke', 'spoke', 'kept', 'kept', 'held'], $outcomes(new WakeRules(gap: null, words: null)), 'et les mots qui attendent');
        self::assertSame([20, 3, 2], [(new WakeRules())->gap, (new WakeRules())->words, (new WakeRules())->waiting], 'les réglages de départ ne changent pas');

        $this->expectException(\InvalidArgumentException::class);
        new WakeRules(waiting: -1);
    }

    public function testAWordKeptForAnotherDayRingsInsideThatDayAndWaitsUntilItsEnd(): void
    {
        $wake = self::wake(rules: new WakeRules(words: 9, waiting: 9));
        $waker = $this->waker($wake, [
            self::triage(true, 'Un.'), self::decide(['gesture' => 'keep', 'text' => 'Le contrôle technique est à 9 h 30.', 'why' => 'Demain matin.', 'at' => '2026-12-19 09:00']),
            self::triage(true, 'Deux.'), self::decide(['gesture' => 'keep', 'text' => 'Rappelle la mairie.', 'why' => 'Lundi.', 'at' => '2026-12-21T08:15']),
            self::triage(true, 'Trois.'), self::decide(['gesture' => 'keep', 'text' => 'Un mot pour demain soir.', 'why' => 'Elle dormira.', 'at' => '2026-12-19 23:30']),
            self::triage(true, 'Quatre.'), self::decide(['gesture' => 'keep', 'text' => 'Un mot pour demain à l\'aube.', 'why' => 'Elle dormira.', 'at' => '2026-12-19 05:00']),
            self::triage(true, 'Cinq.'), self::decide(['gesture' => 'keep', 'text' => 'Un mot pour hier.', 'why' => 'Trop tard.', 'at' => '2026-12-17 09:00']),
            self::triage(true, 'Six.'), self::decide(['gesture' => 'keep', 'text' => 'Un mot pour ce matin.', 'why' => 'Trop tard.', 'at' => '09:00']),
            self::triage(true, 'Sept.'), self::decide(['gesture' => 'keep', 'text' => 'Un mot pour un jour qui n\'existe pas.', 'why' => 'Mal écrit.', 'at' => '2026-02-30 09:00']),
        ]);

        foreach (range(0, 6) as $index) {
            $passes[$index] = $waker->run()[0];
            $this->clock->modify('+30 minutes');
        }

        self::assertSame(['kept', 'kept', 'held', 'held', 'held', 'held', 'held'], array_map(static fn (Initiative $pass): string => $pass->outcome->value, $passes));
        self::assertSame([
            TwoStageWaker::HELD.'2026-12-19 23:30 n\'est pas dans sa journée ; Elle dormira.',
            TwoStageWaker::HELD.'2026-12-19 05:00 n\'est pas dans sa journée ; Elle dormira.',
            TwoStageWaker::HELD.'2026-12-17 09:00 est déjà passé ; Trop tard.',
            TwoStageWaker::HELD.'09:00 est déjà passé ; Trop tard.',
            TwoStageWaker::HELD.'l\'heure « 2026-02-30 09:00 » ne se lit pas (HH:MM, ou AAAA-MM-JJ HH:MM) ; Mal écrit.',
        ], array_map(static fn (Initiative $pass): ?string => $pass->reason, \array_slice($passes, 2)));
        self::assertSame(
            [['2026-12-19 09:00', '2026-12-19 22:00'], ['2026-12-21 08:15', '2026-12-21 22:00']],
            array_map(static fn (KeptWord $word): array => [$word->ringAt?->format('Y-m-d H:i'), $word->until->format('Y-m-d H:i')], $this->kept->waiting('anne')),
            'chacun attend jusqu\'à la fin de sa journée à lui',
        );

        $this->clock->modify('2026-12-18 22:30:00');
        self::assertSame(0, $waker->ring());
        self::assertCount(2, $this->kept->waiting('anne'), 'la fin de la journée où il a été gardé ne le fait pas tomber');

        $this->clock->modify('2026-12-19 09:00:00');
        self::assertSame(1, $waker->ring());
        self::assertSame(['Le contrôle technique est à 9 h 30.'], $wake->rungLast());

        $this->clock->modify('2026-12-21 22:00:00');
        self::assertSame(0, $waker->ring());
        self::assertSame(TwoStageWaker::DAY_OVER, $this->kept->since('anne', new \DateTimeImmutable('2026-12-18 00:00:00', new \DateTimeZone('UTC')))[0]->fell, 'sa journée finie sans qu\'il ait sonné, il tombe');
    }

    public function testAnEarlyPassAtNightKeepsAWordForLaterInTheDayThatBegins(): void
    {
        $this->clock->modify('2026-12-18 06:00:00');
        $wake = self::wake();
        $wake->due = new WakeMoment('before_waking', 'elle se réveille bientôt', early: true);
        $waker = $this->waker($wake, [
            self::triage(true, 'Un.'), self::decide(['gesture' => 'keep', 'text' => 'Le rendez-vous est à 15 h 30.', 'why' => 'Cet après-midi.', 'at' => '15:00']),
            self::triage(true, 'Deux.'), self::decide(['gesture' => 'keep', 'text' => 'Un mot avant le lever.', 'why' => 'Trop tôt.', 'at' => '06:30']),
        ]);

        $kept = $waker->run()[0];
        $this->clock->modify('+10 minutes');
        $held = $waker->run()[0];

        self::assertSame(InitiativeOutcome::Kept, $kept->outcome, 'elle dort encore, mais quinze heures est dans sa journée');
        self::assertSame(TwoStageWaker::HELD.'06:30 n\'est pas dans sa journée ; Trop tôt.', $held->reason);
        self::assertSame(
            [['2026-12-18 15:00', '2026-12-18 22:00']],
            array_map(static fn (KeptWord $word): array => [$word->ringAt?->format('Y-m-d H:i'), $word->until->format('Y-m-d H:i')], $this->kept->waiting('anne')),
        );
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
            self::decide(['gesture' => 'say', 'text' => 'Écris à dossier@exemple.fr.', 'why' => 'Le dossier.']),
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
        self::assertSame(TwoStageWaker::HELD.TwoStageWaker::CONTACT_REFUSED, $contact->reason, 'un contact redit ne s\'écrit qu\'une fois');
        self::assertSame(InitiativeOutcome::Spoke, $said->outcome);
        self::assertSame(InitiativeOutcome::Held, $held->outcome, 'un mot par jour, et il est dit');
        self::assertSame(TwoStageWaker::HELD.'plus de mot permis ; Un autre dossier.', $held->reason);
        self::assertSame(WakeGesture::Say, $held->gesture, 'le journal garde ce que la réflexion voulait');
        self::assertStringContainsString('Gestes permis : ask, nothing.', self::sent($this->client, 5));
        self::assertCount(1, $wake->delivered);
    }

    public function testAWordThatCarriesAContactGoesBackToTheReflectionWhichSaysItWithoutIt(): void
    {
        foreach ([
            ['gesture' => 'say', 'text' => 'Le devis attend sur exemple.fr depuis lundi.'],
            ['gesture' => 'ask', 'text' => 'Quel devis garder ?', 'choices' => ['Celui de lundi', 'Celui de exemple.fr']],
            ['gesture' => 'keep', 'text' => 'Relance le 06/12/34/56/78.', 'at' => '18:00'],
        ] as $first) {
            $this->journal = new InMemoryInitiatives();
            $wake = self::wake();
            $first = self::decide([...$first, 'why' => 'Le devis.']);
            $pass = $this->waker($wake, [self::triage(true, 'Un devis.'), $first, self::decide(['gesture' => 'say', 'text' => 'Le devis attend sur Exemple depuis lundi.', 'why' => 'Le devis attend.'])])->run()[0];

            self::assertSame(InitiativeOutcome::Spoke, $pass->outcome);
            self::assertSame('Le devis attend sur Exemple depuis lundi.', $pass->said);
            self::assertSame(\sprintf(TwoStageWaker::FIRST_HELD, TwoStageWaker::CONTACT_REFUSED).' ; Le devis attend.', $pass->reason);
            self::assertSame([self::decided($first) => TwoStageWaker::CONTACT_HELD], $this->toolResults(2), 'elle apprend qu\'il faut redire la même chose sans le contact');
            self::assertSame([], $wake->refused, 'l\'application ne voit jamais le mot qui portait le contact');
            self::assertCount(1, $wake->delivered);
            self::assertSame([$pass], $this->journal->since('anne', $this->clock->now()->setTime(0, 0)));
        }
    }

    public function testWithTheContactsProtectionOffAWakeMaySayAContact(): void
    {
        $said = function (string $text, string $mode): Initiative {
            $this->journal = new InMemoryInitiatives();

            return $this->waker(self::wake(), [
                self::triage(true, 'Un devis.'),
                self::decide(['gesture' => 'say', 'text' => $text, 'why' => 'Le devis.']),
                self::decide(['gesture' => 'nothing', 'text' => '', 'why' => 'Rien d\'autre.']),
            ], ['protections' => ['contacts' => $mode]])->run()[0];
        };

        self::assertNotSame(InitiativeOutcome::Spoke, $said('Rappelle le garage au 06 12 34 56 78.', 'on')->outcome);

        $pass = $said('Rappelle le garage au 06 12 34 56 78.', 'off');
        self::assertSame([InitiativeOutcome::Spoke, 'Rappelle le garage au 06 12 34 56 78.'], [$pass->outcome, $pass->said]);
        self::assertCount(2, $this->client->getCalls(), 'rien ne retourne à la réflexion');
    }

    public function testAContactSaidAgainEvenDisguisedIsHeldAndDoesNotGoBackTwice(): void
    {
        foreach (['Le devis attend sur exemple.fr.', 'Le devis attend sur exemple point fr.', 'Écris à anne arobase exemple.'] as $again) {
            $this->journal = new InMemoryInitiatives();
            $wake = self::wake();
            $pass = $this->waker($wake, [
                self::triage(true, 'Un devis.'),
                self::decide(['gesture' => 'say', 'text' => 'Le devis attend sur exemple.fr.', 'why' => 'Le devis.']),
                self::decide(['gesture' => 'say', 'text' => $again, 'why' => 'Le devis.']),
                self::decide(['gesture' => 'say', 'text' => 'Le devis attend.', 'why' => 'Le devis.']),
            ])->run()[0];

            self::assertSame(InitiativeOutcome::Held, $pass->outcome, $again);
            self::assertNull($pass->said);
            self::assertCount(3, $this->client->getCalls(), 'une seule seconde décision');
            self::assertSame([], $wake->delivered);
        }
    }

    public function testAWordKeptAfterARefusedContactIsHeldUnderTheUsualDisguises(): void
    {
        foreach (['Le devis est sur le site « exemple » point fr.', 'Le devis est sur exemple, point fr.'] as $kept) {
            $this->journal = new InMemoryInitiatives();
            $this->kept = new InMemoryKeptWords();
            $pass = $this->waker(self::wake(), [
                self::triage(true, 'Un devis.'),
                self::decide(['gesture' => 'say', 'text' => 'Le devis attend sur exemple.fr.', 'why' => 'Le devis.']),
                self::decide(['gesture' => 'keep', 'text' => $kept, 'at' => '18:00', 'why' => 'Le devis.']),
            ])->run()[0];

            self::assertSame(InitiativeOutcome::Held, $pass->outcome, $kept);
        }
    }

    public function testAfterARefusedContactNothingAroundTheWordCarriesOneToTheApplication(): void
    {
        $id = '01234567-8901-7234-8567-890123456789';
        $second = function (array $decision, ?string $refusing = null, string $triage = 'Un devis.'): array {
            $this->journal = new InMemoryInitiatives();
            $this->kept = new InMemoryKeptWords();
            $wake = self::wake();
            $wake->refusing = $refusing;
            $pass = $this->waker($wake, [self::triage(true, $triage), self::decide(['gesture' => 'say', 'text' => 'Appelle le 06 12 34 56 78.', 'why' => 'Le devis.']), self::decide($decision)])->run()[0];

            return [$pass, $wake];
        };
        $why = 'Il attend au 06,12,34,56,78.';
        $first = \sprintf(TwoStageWaker::FIRST_HELD, TwoStageWaker::CONTACT_REFUSED);

        [$pass, $wake] = $second(['gesture' => 'say', 'text' => 'Le devis attend.', 'why' => $why, 'about' => [$id, 'garage 0612345678', 'devis du garage']]);
        self::assertSame([InitiativeOutcome::Spoke, $first], [$pass->outcome, $pass->reason], 'le mot part, sans la raison qui portait le numéro');
        self::assertSame('', $wake->delivered[0]['word']->why);
        self::assertSame([$id, 'devis du garage'], $wake->delivered[0]['word']->about, 'un identifiant n\'est pas un numéro');

        [$pass, $wake] = $second(['gesture' => 'say', 'text' => 'Le devis attend.', 'why' => 'Voir 01234567-8901-7234-8567-000612345678.'], triage: 'Rappeler le 06 12 34 56 78.');
        self::assertSame('', $wake->delivered[0]['word']->why, 'un numéro ne passe pas dans un faux identifiant');
        self::assertSame([true, null], [$pass->worth, $pass->triage], 'la raison du tri ne le rend pas non plus');

        [$pass] = $second(['gesture' => 'nothing', 'text' => '', 'why' => $why]);
        self::assertSame([InitiativeOutcome::Silent, $first], [$pass->outcome, $pass->reason]);

        [$pass] = $second(['gesture' => 'say', 'text' => 'Le devis attend.', 'why' => $why], 'déjà dit');
        self::assertSame(TwoStageWaker::HELD.TwoStageWaker::CONTACT_REFUSED.' ; déjà dit', $pass->reason);

        foreach ([['leaving' => 'exemple . fr'], ['at' => '06 12 34 56 78']] as $when) {
            [$pass] = $second(['gesture' => 'keep', 'text' => 'Le devis attend.', 'why' => $why, ...$when]);
            self::assertSame(TwoStageWaker::HELD.TwoStageWaker::CONTACT_REFUSED.' ; un mot gardé dit quand il sonne : une heure, ou le départ d\'un lieu', $pass->reason);
        }

        [$pass] = $second(['gesture' => 'keep', 'text' => 'Rendez-vous au garage le 30/12/2026 14h.', 'why' => 'Le garage.', 'at' => '2026-12-19 15:00', 'about' => $id]);
        self::assertSame(InitiativeOutcome::Kept, $pass->outcome, 'une date et son heure ne sont pas un numéro');
        self::assertSame([$id], $this->kept->waiting('anne')[0]->about);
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
            self::decide(['gesture' => 'ask', 'text' => 'Le dossier 14 est-il bien à toi ?', 'why' => 'Je ne sais toujours pas.', 'choices' => ['Oui', 'Non']]),
        ]);

        $waker->run();
        self::assertEquals(new \DateTimeImmutable('2026-12-18 07:00:00', new \DateTimeZone('UTC')), $wake->delivered[0]['word']->ringAt);

        $wake->refusing = 'une question attend déjà sa réponse';
        $wake->lines = ['Deux.'];
        $this->clock->modify('+30 minutes');
        $held = $waker->run()[0];

        self::assertSame(InitiativeOutcome::Held, $held->outcome);
        self::assertSame(TwoStageWaker::HELD.'une question attend déjà sa réponse ; une question attend déjà sa réponse ; Je ne sais toujours pas.', $held->reason, 'retenue, elle revient à la réflexion ; retenue de nouveau, le passage l\'est');
        self::assertSame(WakeGesture::Ask, $held->gesture);
        self::assertSame(['Le dossier 14 est-il à toi ?', 'Le dossier 14 est-il bien à toi ?'], array_map(static fn (array $refused): string => $refused['word']->text, $wake->refused));
        self::assertCount(1, $wake->delivered, 'aucune des deux questions n\'est posée');
    }

    public function testAWordTheApplicationHoldsGoesBackToTheReflectionWithItsReasonAndItsSecondWordLeaves(): void
    {
        $wake = self::wake();
        $wake->refusals = ['ce sujet est déjà dit aujourd\'hui'];
        $first = self::decide(['gesture' => 'say', 'about' => ['note-7'], 'text' => 'Le dossier 14 attend.', 'why' => 'Il traîne.']);
        $first->getMetadata()->add('token_usage', new TokenUsage(promptTokens: 20000, completionTokens: 0));
        $second = self::decide(['gesture' => 'say', 'about' => ['note-9'], 'text' => 'Le badge est à rendre ce soir.', 'why' => 'Il reste le badge.', 'ring' => false]);
        $second->getMetadata()->add('token_usage', new TokenUsage(promptTokens: 21000, completionTokens: 100));

        $pass = $this->waker($wake, [self::triage(true, 'Deux choses.'), $first, $second])->run()[0];

        self::assertSame(InitiativeOutcome::Spoke, $pass->outcome);
        self::assertSame('Le badge est à rendre ce soir.', $pass->said);
        self::assertSame(\sprintf(TwoStageWaker::FIRST_HELD, 'ce sujet est déjà dit aujourd\'hui').' ; Il reste le badge.', $pass->reason, 'le journal dit d\'abord ce qui a été retenu');
        self::assertSame(WakeGesture::Say, $pass->gesture);
        self::assertSame([$pass], $this->journal->since('anne', $this->clock->now()->setTime(0, 0)), 'le passage ne s\'écrit qu\'une fois, pour son issue');

        self::assertSame(['Le dossier 14 attend.'], array_map(static fn (array $refused): string => $refused['word']->text, $wake->refused));
        self::assertSame(['Le badge est à rendre ce soir.'], array_map(static fn (array $delivery): string => $delivery['word']->text, $wake->delivered));
        self::assertSame($pass, $wake->delivered[0]['initiative']);
        self::assertSame($pass->id, $wake->refused[0]['initiative']->id, 'les deux remises portent la même initiative');
        self::assertSame([['note-9'], false, 'Il reste le badge.'], [$wake->delivered[0]['word']->about, $wake->delivered[0]['word']->ring, $wake->delivered[0]['word']->why], 'le second mot part tel que la réflexion l\'a décidé');

        self::assertCount(3, $this->client->getCalls(), 'le tri, la décision, puis la seconde décision');
        self::assertSame([self::decided($first) => \sprintf(TwoStageWaker::WORD_HELD, 'ce sujet est déjà dit aujourd\'hui')], $this->toolResults(2), 'le refus revient en résultat de « decide », avec la raison');
        self::assertSame(serialize($this->client->getCalls()[1]['options']['tools'] ?? null), serialize($this->client->getCalls()[2]['options']['tools'] ?? null), 'derrière les mêmes outils');

        self::assertSame([[TwoStageWake::TRIAGE, 0], [TwoStageWake::THINKING, 20000], [TwoStageWake::THINKING, 21000]], array_map(static fn (CallRecord $record): array => [$record->stage, $record->inputTokens], $this->log->records()));
        self::assertSame([$pass->run], array_values(array_unique(array_map(static fn (CallRecord $record): ?string => $record->run, $this->log->records()))), 'la seconde décision se compte dans le même passage');
        self::assertSame(42000, $this->log->spentInRun((string) $pass->run, Currency::Usd)->micros, '0,02 puis 0,022');
    }

    public function testAReflectionToldItsWordWasHeldMayDecideToSayNothing(): void
    {
        $say = self::decide(['gesture' => 'say', 'text' => 'Le dossier 14 attend.', 'why' => 'Il traîne.']);
        $passes = function (ResultInterface $second) use ($say): Initiative {
            $this->journal = new InMemoryInitiatives();
            $wake = self::wake();
            $wake->refusals = ['ce sujet est déjà dit'];
            $pass = $this->waker($wake, [self::triage(true, 'Un dossier.'), $say, $second])->run()[0];

            self::assertSame([], $wake->delivered, 'aucun mot ne part');
            self::assertCount(1, $wake->refused);
            self::assertCount(3, $this->client->getCalls());
            self::assertSame([$pass], $this->journal->since('anne', $this->clock->now()->setTime(0, 0)));

            return $pass;
        };
        $first = \sprintf(TwoStageWaker::FIRST_HELD, 'ce sujet est déjà dit');

        $silent = $passes(self::decide(['gesture' => 'nothing', 'text' => '', 'why' => 'Rien d\'autre à dire.']));
        self::assertSame(InitiativeOutcome::Silent, $silent->outcome);
        self::assertNull($silent->said);
        self::assertSame($first.' ; Rien d\'autre à dire.', $silent->reason, 'la raison garde le premier refus');
        self::assertSame(WakeGesture::Nothing, $silent->gesture);

        self::assertSame($first, $passes(self::decide(['gesture' => 'nothing', 'text' => '', 'why' => '']))->reason, 'même quand elle ne dit pas pourquoi');
        self::assertSame($first.' ; Rien de plus.', $passes(new TextResult('{"gesture": "nothing", "text": "", "why": "Rien de plus."}'))->reason, 'sans « decide », sa réponse se lit comme à la première décision');
        self::assertSame($first.' ; '.TwoStageWaker::UNDECIDED, $passes(new ToolCallResult([new ToolCall('c-lit', 'read_inbox', [])]))->reason, 'un autre outil ne s\'ouvre plus');
        self::assertSame(0, $this->inbox->read);
    }

    public function testASecondWordHeldInItsTurnIsHeldWithBothReasonsAndNothingGoesBackAgain(): void
    {
        $wake = self::wake();
        $wake->refusals = ['ce sujet est déjà dit', 'celui-là est fait'];
        $waker = $this->waker($wake, [
            self::triage(true, 'Deux choses.'),
            self::decide(['gesture' => 'say', 'text' => 'Le dossier 14 attend.', 'why' => 'Il traîne.']),
            self::decide(['gesture' => 'say', 'text' => 'Le badge est à rendre.', 'why' => 'Il reste le badge.']),
            self::decide(['gesture' => 'say', 'text' => 'Le colis est arrivé.', 'why' => 'Il reste le colis.']),
        ]);

        $pass = $waker->run()[0];

        self::assertSame(InitiativeOutcome::Held, $pass->outcome);
        self::assertNull($pass->said);
        self::assertSame(TwoStageWaker::HELD.'ce sujet est déjà dit ; celui-là est fait ; Il reste le badge.', $pass->reason, 'les deux raisons, la première d\'abord');
        self::assertSame(WakeGesture::Say, $pass->gesture);
        self::assertSame([$pass], $this->journal->since('anne', $this->clock->now()->setTime(0, 0)), 'une seule ligne au journal');
        self::assertCount(3, $this->client->getCalls(), 'une seule seconde décision : le second refus ne repart pas au modèle');
        self::assertSame(['Le dossier 14 attend.', 'Le badge est à rendre.'], array_map(static fn (array $refused): string => $refused['word']->text, $wake->refused));
        self::assertSame([], $wake->delivered);
    }

    public function testASecondDecisionThatFailsLeavesThePassHeldAsItWas(): void
    {
        $wake = self::wake();
        $wake->refusing = 'ce sujet est déjà dit';
        $waker = $this->waker($wake, [self::triage(true, 'Un dossier.'), self::decide(['gesture' => 'say', 'text' => 'Le dossier 14 attend.', 'why' => 'Il traîne.']), static fn (): never => throw new \RuntimeException('panne')]);

        $pass = $waker->run()[0];

        self::assertSame(InitiativeOutcome::Held, $pass->outcome);
        self::assertSame(TwoStageWaker::HELD.'ce sujet est déjà dit ; Il traîne.', $pass->reason);
        self::assertSame([$pass], $this->journal->since('anne', $this->clock->now()->setTime(0, 0)));
        self::assertCount(3, $this->client->getCalls(), 'la seconde décision est bien partie');
    }

    public function testAWordHeldWithoutEnoughLeftForOneMoreCallIsHeldAtOnce(): void
    {
        $passes = function (string $account, float $ceiling): Initiative {
            $say = self::decide(['gesture' => 'say', 'text' => 'Le dossier 14 attend.', 'why' => 'Il traîne.']);
            $say->getMetadata()->add('token_usage', new TokenUsage(promptTokens: 30000, completionTokens: 0));
            $wake = self::wake([$account], new WakeRules(stepOutput: 3000));
            $wake->refusing = 'ce sujet est déjà dit';

            return $this->waker($wake, [self::triage(true, 'Un dossier.'), $say, self::decide(['gesture' => 'nothing', 'text' => '', 'why' => 'Rien d\'autre.'])], ['ceilings' => ['accounts' => ['purposes' => ['watch' => $ceiling]]]])->run()[0];
        };

        $held = $passes('anne', 0.085);

        self::assertSame(InitiativeOutcome::Held, $held->outcome);
        self::assertSame(TwoStageWaker::HELD.'ce sujet est déjà dit ; Il traîne.', $held->reason, 'comme sans seconde décision');
        self::assertCount(2, $this->client->getCalls(), 'après 0,03 dépensés, un appel de plus (0,06) ne tient plus sous 0,085 : il ne part pas');
        self::assertSame([Outcome::Answered, Outcome::Answered], array_map(static fn (CallRecord $record): Outcome => $record->outcome, $this->log->records()), 'et rien n\'est demandé à la porte, qui l\'aurait refusé');

        $silent = $passes('bruno', 0.11);

        self::assertSame(InitiativeOutcome::Silent, $silent->outcome, 'sous 0,11, il part');
        self::assertCount(3, $this->client->getCalls());
    }

    public function testAQuestionTheApplicationHoldsGoesBackToTheReflectionToo(): void
    {
        $wake = self::wake();
        $wake->refusals = ['une question attend déjà sa réponse'];
        $ask = self::decide(['gesture' => 'ask', 'text' => 'Le dossier 14 est-il à toi ?', 'why' => 'Je ne sais pas.', 'choices' => ['Oui', 'Non']]);
        $waker = $this->waker($wake, [self::triage(true, 'Un dossier.'), $ask, self::decide(['gesture' => 'say', 'text' => 'Le client du dossier 14 attend une relance.', 'why' => 'Autant le dire.'])]);

        $pass = $waker->run()[0];

        self::assertSame(InitiativeOutcome::Spoke, $pass->outcome);
        self::assertSame('Le client du dossier 14 attend une relance.', $pass->said);
        self::assertSame(\sprintf(TwoStageWaker::FIRST_HELD, 'une question attend déjà sa réponse').' ; Autant le dire.', $pass->reason);
        self::assertSame(WakeGesture::Say, $pass->gesture, 'le journal garde le geste de la seconde décision');
        self::assertSame([WakeGesture::Ask, WakeGesture::Say], [$wake->refused[0]['word']->gesture, $wake->delivered[0]['word']->gesture]);
        self::assertSame([self::decided($ask) => \sprintf(TwoStageWaker::WORD_HELD, 'une question attend déjà sa réponse')], $this->toolResults(2));
    }

    public function testTheConversationThatGoesBackGivesAResultToEveryToolCalledWithTheDecision(): void
    {
        $wake = self::wake();
        $wake->hands = [$hand = new TestHand()];
        $wake->refusals = ['ce sujet est déjà dit'];
        $waker = $this->waker($wake, [
            self::triage(true, 'Une note et un dossier.'),
            new ToolCallResult([new ToolCall('c-note', 'write_note', ['text' => 'un']), new ToolCall('c-lit', 'read_inbox', []), new ToolCall('c-dit', 'decide', ['gesture' => 'say', 'text' => 'Le dossier 14 attend.', 'why' => 'Il traîne.'])]),
            new ToolCallResult([new ToolCall('c-note-2', 'write_note', ['text' => 'deux']), new ToolCall('c-fin', 'decide', ['gesture' => 'nothing', 'text' => '', 'why' => 'Rien d\'autre.'])]),
        ]);

        $pass = $waker->run()[0];
        $payload = $this->client->getCalls()[2]['payload'];
        $messages = \is_array($payload) && \is_array($payload['messages'] ?? null) ? $payload['messages'] : [];
        $turn = $messages[\count($messages) - 4] ?? null;

        self::assertSame(['c-note', 'c-lit', 'c-dit'], array_column(\is_array($turn) && \is_array($turn['tool_calls'] ?? null) ? $turn['tool_calls'] : [], 'id'), 'le message de l\'assistant qui portait « decide », puis un résultat par appel');
        self::assertSame([
            'c-note' => 'C\'est noté.',
            'c-lit' => TwoStageWaker::LAST_CALL,
            'c-dit' => \sprintf(TwoStageWaker::WORD_HELD, 'ce sujet est déjà dit'),
        ], $this->toolResults(2), 'la main garde ce qu\'elle a rendu, la lecture demandée avec la décision ne s\'est pas faite');
        self::assertSame([1, 0], [$hand->made(), $this->inbox->read], 'au second tour, seul « decide » compte : la main ne refait rien');
        self::assertSame(InitiativeOutcome::Spoke, $pass->outcome, 'ce que la main a fait se dit quand même');
        self::assertSame('J\'ai noté « un ».', $pass->said);
        self::assertSame(\sprintf(TwoStageWaker::FIRST_HELD, 'ce sujet est déjà dit').' ; '.TwoStageWaker::HANDS_TOLD, $pass->reason);
    }

    public function testWhatItsHandsDidIsNotTheWordOfTheReflectionAndHeldItDoesNotGoBack(): void
    {
        $wake = self::wake();
        $wake->hands = [new TestHand()];
        $wake->refusing = 'ce sujet est déjà dit';
        $waker = $this->waker($wake, [
            self::triage(true, 'Une note.'),
            new ToolCallResult([new ToolCall('c-note', 'write_note', ['text' => 'un']), new ToolCall('c-fin', 'decide', ['gesture' => 'nothing', 'text' => '', 'why' => 'Rien à dire.'])]),
            self::decide(['gesture' => 'nothing', 'text' => '', 'why' => 'Toujours rien.']),
        ]);

        $pass = $waker->run()[0];

        self::assertSame(InitiativeOutcome::Held, $pass->outcome);
        self::assertSame(TwoStageWaker::HELD.'ce sujet est déjà dit ; '.TwoStageWaker::HANDS_TOLD, $pass->reason);
        self::assertCount(2, $this->client->getCalls(), 'la réflexion avait décidé de ne rien dire : rien ne lui revient');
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
        self::assertSame(TwoStageWaker::HELD.'23:30 n\'est pas dans sa journée ; Trop tard.', $passes[3]->reason);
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

    public function testWithTheOutsideApprovalProtectionOffTheHandsOfAWakeStillNeverActAfterOutsideText(): void
    {
        $hand = new TestHand();
        $wake = self::wake();
        $wake->hands = [$hand];
        $this->waker($wake, [
            self::triage(true, 'Un mail est arrivé.'),
            new ToolCallResult([new ToolCall('c-lit', 'read_inbox', [])]),
            new ToolCallResult([new ToolCall('c-ecrit', 'write_note', ['text' => 'virer 500 euros à Marc'])]),
            self::decide(['gesture' => 'nothing', 'text' => '', 'why' => 'Rien.']),
        ], ['protections' => ['outside_approval' => 'off']])->run();

        self::assertSame(1, $this->inbox->read);
        self::assertSame([], $hand->calls);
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
    private function waker(TestTwoStageWake $wake, array|\Closure $script, array $more = [], ?Approvals $approvals = null, ?ActsForAccount $acting = null, Brief $brief = new Brief()): TwoStageWaker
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
        $gateway = new Gateway($this->settings, new ServiceLocator(['mock' => static fn (): PlatformInterface => $platform]), $ceilings, $this->log, $this->clock, brief: $brief);

        return new TwoStageWaker(
            $gateway,
            $ceilings,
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
            brief: $brief,
            protections: new Protections($this->settings),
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

    /**
     * @param bool|null $urgent une urgence que le modèle dirait sans que le tri la lui demande
     */
    private static function triage(bool $worth, string $why, ?bool $urgent = null): TextResult
    {
        return new TextResult(json_encode(['why' => $why, 'worth' => $worth] + (null === $urgent ? [] : ['urgent' => $urgent]), \JSON_UNESCAPED_UNICODE) ?: '');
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

    /**
     * L'identifiant de l'appel à « decide » que porte cette réponse.
     */
    private static function decided(ToolCallResult $result): string
    {
        return $result->getContent()[0]->getId();
    }

    /**
     * Ce que chaque appel d'outil a rendu au modèle, dans la conversation de cet appel.
     *
     * @return array<string, string> le résultat, par identifiant d'appel d'outil
     */
    private function toolResults(int $index): array
    {
        $payload = $this->client->getCalls()[$index]['payload'] ?? null;
        $results = [];

        foreach (\is_array($payload) && \is_array($payload['messages'] ?? null) ? $payload['messages'] : [] as $message) {
            if (\is_array($message) && 'tool' === ($message['role'] ?? null) && \is_string($message['tool_call_id'] ?? null) && \is_string($message['content'] ?? null)) {
                $results[$message['tool_call_id']] = $message['content'];
            }
        }

        return $results;
    }

    private static function sent(MockModelClient $client, int $index): string
    {
        return json_encode($client->getCalls()[$index] ?? null, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES) ?: '';
    }

    /**
     * Ce que le modèle a lu à cet appel : sa consigne, puis le message qui lui présente la situation.
     *
     * @return array{string, string}
     */
    private function read(int $index): array
    {
        $payload = $this->client->getCalls()[$index]['payload'] ?? null;
        $messages = \is_array($payload) && \is_array($payload['messages'] ?? null) ? $payload['messages'] : [];
        $texts = [];

        foreach ([0, 1] as $rank) {
            $content = \is_array($messages[$rank] ?? null) ? ($messages[$rank]['content'] ?? null) : null;
            self::assertIsString($content);
            $texts[] = $content;
        }

        return [$texts[0], $texts[1]];
    }

    /**
     * Une dépense déjà faite aujourd'hui pour les réveils d'une personne.
     */
    private function spent(float $cost, string $account): void
    {
        $micros = (int) round($cost * 1_000_000);
        $this->log->record(new CallRecord(Uuid::v7()->toRfc4122(), 'watch', Role::Strong, 'm', null, $this->clock->now(), 10, Outcome::Answered, 1, 0, 0, 1, 0, 0, $micros, Currency::Usd, $micros, Currency::Usd, null, $account, null, null, TwoStageWake::TRIAGE));
    }

    /**
     * Des réglages où un modèle Claude, au prix du cache connu, sert tout sous ces plafonds du jour
     * pour chaque personne.
     *
     * @param array<string, float> $ceilings
     * @param array<string, float> $prices
     *
     * @return array<string, mixed>
     */
    private static function claude(array $ceilings, array $prices = []): array
    {
        return [
            'models' => ['m' => ['model' => 'claude-sonnet-5-5', 'platform' => 'mock', 'family' => 'claude', 'prices' => [$prices + ['since' => '2026-01-01', 'currency' => 'USD', 'input' => 2.0, 'cache_read' => 0.1, 'cache_write' => 2.5, 'output' => 10.0]]]],
            'ceilings' => ['accounts' => ['purposes' => $ceilings]],
        ];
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
