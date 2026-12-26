<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit\Memory;

use ArnaudMoncondhuy\Synapse\Editing\SettingsSchema;
use ArnaudMoncondhuy\Synapse\Evidence;
use ArnaudMoncondhuy\Synapse\EvidenceKinds;
use ArnaudMoncondhuy\Synapse\EvidenceReference;
use ArnaudMoncondhuy\Synapse\EvidenceResolver;
use ArnaudMoncondhuy\Synapse\Fact;
use ArnaudMoncondhuy\Synapse\FactCertainty;
use ArnaudMoncondhuy\Synapse\FactOrigin;
use ArnaudMoncondhuy\Synapse\FactStatus;
use ArnaudMoncondhuy\Synapse\Gateway\GestureQuota;
use ArnaudMoncondhuy\Synapse\Memory\CloseFact;
use ArnaudMoncondhuy\Synapse\Memory\FactRevision;
use ArnaudMoncondhuy\Synapse\Memory\FileFact;
use ArnaudMoncondhuy\Synapse\Memory\MergeFacts;
use ArnaudMoncondhuy\Synapse\Memory\RetainFact;
use ArnaudMoncondhuy\Synapse\Memory\ReviseFact;
use ArnaudMoncondhuy\Synapse\Memory\RevisionBounds;
use ArnaudMoncondhuy\Synapse\Memory\RevisionVerdict;
use ArnaudMoncondhuy\Synapse\MemoryScope;
use ArnaudMoncondhuy\Synapse\Reliability;
use ArnaudMoncondhuy\Synapse\SettingsVersion;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryFacts;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryGestures;
use ArnaudMoncondhuy\Synapse\Testing\InMemorySettingsStore;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class FactRevisionTest extends TestCase
{
    private InMemoryFacts $facts;

    private EvidenceKinds $kinds;

    private MockClock $clock;

    /** @var array<string, string> les notes de l'application, par identifiant */
    private array $notes = ['n-1' => 'Garage mardi 9 h.', 'n-2' => 'Le garage a avancé au lundi.', 'n-3' => 'Code du portail : 4512.'];

    /** @var list<string> les notes devenues secrètes */
    private array $secret = [];

    protected function setUp(): void
    {
        $this->facts = new InMemoryFacts();
        $this->kinds = EvidenceKinds::declared(['note' => ['rank' => 'life', 'source' => true, 'label' => 'Une note']]);
        $this->clock = new MockClock('2026-12-21 03:15:00');
    }

    public function testARevisionRetainsChangesAndMergesWithinItsBounds(): void
    {
        $retains = array_map(static fn (int $i): RetainFact => new RetainFact('Fait numéro '.$i.'.', 'Vu dans une note.', FactCertainty::Probable, [self::note('n-1')]), range(1, 7));

        $outcome = $this->revision(bounds: new RevisionBounds(retained: 5))->apply('anne', new RevisionVerdict(retains: $retains), []);

        self::assertCount(5, $outcome->retained);
        self::assertCount(5, $this->facts->ofAccount('anne'));
        self::assertStringContainsString('de trop', implode(' ', $outcome->refused));

        $ids = array_map(static fn (Fact $fact): string => $fact->id, $outcome->retained);
        $closes = array_map(static fn (string $id): CloseFact => new CloseFact($id, 'Plus vrai.'), $ids);
        $closed = $this->revision(bounds: new RevisionBounds(changes: 3))->apply('anne', new RevisionVerdict(changes: $closes), []);

        self::assertCount(3, $closed->closed);
        self::assertCount(2, $this->facts->ofAccount('anne'), 'deux faits valent encore');
        self::assertCount(5, $this->facts->ofAccount('anne', closedToo: true), 'un fait retiré se ferme, il ne s\'efface pas');
    }

    public function testTheModelDoesNotMakeThePersonSpeak(): void
    {
        $outcome = $this->revision()->apply('anne', new RevisionVerdict(retains: [
            new RetainFact('Aime le jazz.', 'Elle l\'a dit.', FactCertainty::Sure, [new EvidenceReference(EvidenceKinds::SAID, null, 'J\'aime le jazz.')]),
            new RetainFact('Aime le rock.', 'Elle l\'a accepté.', FactCertainty::Sure, [new EvidenceReference(EvidenceKinds::ACCEPTED, null, 'Aime le rock.')]),
        ]), []);

        self::assertSame([], $outcome->retained, 'les mots de la personne ne s\'écrivent que par le code');
        self::assertStringContainsString('ne se cite pas', $outcome->refused[0]);
    }

    public function testEveryProofIsCheckedAgainstItsSourceBeforeItIsTaken(): void
    {
        $outcome = $this->revision()->apply('anne', new RevisionVerdict(retains: [
            new RetainFact('Va au garage mardi.', 'Vu dans une note.', FactCertainty::Probable, [new EvidenceReference('note', 'n-1', 'Garage le dimanche, inventé.')]),
            new RetainFact('A un chien.', 'Vu dans une note.', FactCertainty::Probable, [new EvidenceReference('note', 'n-404', 'Une note qui n\'existe pas.')]),
        ]), []);

        self::assertCount(1, $outcome->retained);
        self::assertSame('Garage mardi 9 h.', $outcome->retained[0]->evidence[0]->text, 'le texte de la preuve vient de la source, pas du modèle');
        self::assertStringContainsString('ne tient plus à sa source', implode(' ', $outcome->refused));
    }

    public function testWithoutAResolverOnlyProofsWithoutSourceAndWebPagesAreTaken(): void
    {
        $kinds = EvidenceKinds::declared(['note' => ['rank' => 'life', 'source' => true], 'habit' => ['rank' => 'life']]);
        $revision = new FactRevision($this->facts, $kinds, $this->clock);

        $outcome = $revision->apply('anne', new RevisionVerdict(retains: [
            new RetainFact('Court le dimanche.', 'Une habitude.', FactCertainty::Probable, [new EvidenceReference('habit', null, 'Course chaque dimanche.')]),
            new RetainFact('Son club joue le samedi.', 'Lu sur le site.', FactCertainty::Probable, [new EvidenceReference('web', 'https://club.example/agenda', 'Matchs le samedi.')]),
            new RetainFact('Va au garage.', 'Une note.', FactCertainty::Probable, [new EvidenceReference('note', 'n-1', 'Garage.')]),
        ]), []);

        self::assertSame(['Court le dimanche.', 'Son club joue le samedi.'], array_map(static fn (Fact $fact): string => $fact->statement, $outcome->retained));
    }

    public function testAFactIsSureOnlyOnThePersonsWordAndANewStatementInheritsNoCertainty(): void
    {
        $outcome = $this->revision()->apply('anne', new RevisionVerdict(retains: [new RetainFact('Va au garage mardi.', 'Vu dans une note.', FactCertainty::Sure, [self::note('n-1')])]), []);
        $fact = $outcome->retained[0];

        self::assertSame(FactCertainty::Probable, $fact->certainty, 'une note peut se tromper, ou être piégée');

        $heard = Fact::retained('0193f1a0-0000-7000-8000-0000000000cc', MemoryScope::Person, 'anne', null, 'anne', 'Va au garage le mardi.', 'Elle l\'a dit.', FactCertainty::Sure, [Evidence::said('Garage mardi.'), self::proof('n-1')], FactOrigin::Assistant, $this->clock->now());
        $this->facts->save($heard);
        self::assertSame(FactCertainty::Sure, $heard->certainty);

        $revised = $this->revision()->apply('anne', new RevisionVerdict(changes: [new ReviseFact($heard->id, 'Va au garage le lundi.', null, FactCertainty::Sure, [self::note('n-2')])]), [$heard->id => $heard->statement]);

        self::assertSame(FactCertainty::Probable, $revised->revised[0]['after']->certainty);
    }

    public function testAFactThePersonFixedIsOnlyRewordedNeverClosedAndCountedPerDay(): void
    {
        $mine = $this->mine('Préfère le tutoiement.');
        $quota = $this->quota(1);
        $revision = $this->revision(quota: $quota);

        $closing = $revision->apply('anne', new RevisionVerdict(changes: [new CloseFact($mine->id, 'Doublon.')]), [$mine->id => $mine->statement]);
        self::assertSame([], $closing->closed);
        self::assertStringContainsString('ne se retire pas', $closing->refused[0]);

        $reworded = $revision->apply('anne', new RevisionVerdict(changes: [new ReviseFact($mine->id, 'Préfère qu\'on la tutoie.')]), [$mine->id => $mine->statement]);
        $after = $reworded->revised[0]['after'];
        self::assertSame('Préfère qu\'on la tutoie.', $after->statement);
        self::assertSame(FactOrigin::Person, $after->origin, 'il reste le sien');
        self::assertSame(FactCertainty::Sure, $after->certainty);
        self::assertContains('Préfère le tutoiement.', array_map(static fn (Evidence $proof): string => $proof->text, $after->shown()), 'ses mots restent parmi les preuves');
        self::assertSame(0, $quota->left(RevisionBounds::PERSON_CHANGES, 'anne'));

        $again = $revision->apply('anne', new RevisionVerdict(changes: [new ReviseFact($mine->id, 'Veut qu\'on la tutoie.')]), [$mine->id => $after->statement]);
        self::assertSame([], $again->revised, 'les faits de la personne se réécrivent un nombre borné de fois par jour');
    }

    public function testAFactThatChangedWhileTheModelReadItIsNotRewrittenOnWhatItSaidBefore(): void
    {
        $mine = $this->mine('Préfère le tutoiement.');

        $outcome = $this->revision()->apply('anne', new RevisionVerdict(changes: [new ReviseFact($mine->id, 'Préfère le vouvoiement.')]), [$mine->id => 'Préfère le vouvoiement, en fait.']);

        self::assertSame([], $outcome->revised);
        self::assertSame('Préfère le tutoiement.', $this->facts->get($mine->id)?->statement);
    }

    public function testARewordingNeverTouchesAFactThatHoldsASecret(): void
    {
        $mine = $this->mine('Le code du portail est 4512, mot de passe : Hx9!kL2#qZ.');

        $outcome = $this->revision()->apply('anne', new RevisionVerdict(changes: [new ReviseFact($mine->id, 'Le code du portail est noté.')]), [$mine->id => $mine->statement]);

        self::assertSame([], $outcome->revised);
        self::assertStringContainsString('secret', $outcome->refused[0]);
    }

    public function testAMergeKeepsTheOldestFactThePersonFixedWithHerWords(): void
    {
        $assistant = $this->retained('Va souvent au garage.', 'n-1', '2026-12-01');
        $hers = $this->mine('Garage le mardi.', '2026-12-05');
        $older = $this->retained('Garage chaque semaine.', 'n-2', '2026-11-20');

        $outcome = $this->revision()->apply('anne', new RevisionVerdict(merges: [new MergeFacts([$assistant->id, $hers->id, $older->id], 'Va au garage chaque mardi.', 'Redits.')]), [
            $assistant->id => $assistant->statement, $hers->id => $hers->statement, $older->id => $older->statement,
        ]);

        self::assertCount(1, $outcome->merged);
        $kept = $outcome->merged[0]['kept'];
        self::assertSame($hers->id, $kept->id, 'le fait de la personne reste, même plus récent');
        self::assertSame('Va au garage chaque mardi.', $kept->statement);
        self::assertSame(FactOrigin::Person, $kept->origin);
        self::assertContains('Garage le mardi.', array_map(static fn (Evidence $proof): string => $proof->text, $kept->shown()));
        self::assertTrue($kept->restsOn('note', 'n-1') && $kept->restsOn('note', 'n-2'), 'les preuves de tous se gardent');

        foreach ($outcome->merged[0]['gone'] as $gone) {
            self::assertSame($hers->id, $gone->replacedBy);
            self::assertTrue($gone->isClosed());
        }
    }

    public function testAPrivateNoteNeverMergesWithANoteOthersRead(): void
    {
        $private = $this->mine('Absente le vendredi.');
        $facts = [$private];

        foreach (['chantier-12' => 'ab', 'chantier-13' => 'ac'] as $subject => $end) {
            $facts[] = $shared = Fact::retained('0193f1a0-0000-7000-8000-0000000000'.$end, MemoryScope::Subject, null, $subject, 'anne', 'Fermé le vendredi.', 'Dit.', FactCertainty::Sure, [Evidence::said('Fermé le vendredi.')], FactOrigin::Person, $this->clock->now());
            $this->facts->save($shared);
        }

        foreach ([[$private, $facts[1]], [$facts[1], $private], [$facts[1], $facts[2]]] as [$a, $b]) {
            $outcome = $this->revision()->apply('anne', new RevisionVerdict(merges: [new MergeFacts([$a->id, $b->id], 'Fermé le vendredi, Anne est absente.', 'Redits.')]), [$a->id => $a->statement, $b->id => $b->statement]);

            self::assertSame([], $outcome->merged);
            self::assertStringContainsString('ne se réunissent pas', $outcome->refused[0]);
        }
    }

    public function testAMergeThePersonRejectedIsNotRedoneAndARejectedFactDoesNotComeBack(): void
    {
        $a = $this->retained('Va souvent au garage.', 'n-1', '2026-12-01');
        $b = $this->retained('Garage chaque semaine.', 'n-2', '2026-12-02');
        $refusedMerge = Fact::retained('0193f1a0-0000-7000-8000-0000000000aa', MemoryScope::Person, 'anne', null, 'anne', 'Va au garage chaque semaine.', 'Une réunion.', FactCertainty::Probable, [self::proof('n-1')], FactOrigin::Assistant, $this->clock->now())
            ->proposing([$b->id, $a->id])
            ->rejected($this->clock->now());
        $this->facts->save($refusedMerge);

        $outcome = $this->revision()->apply('anne', new RevisionVerdict(
            merges: [new MergeFacts([$a->id, $b->id], 'Va au garage toutes les semaines.', 'Redits.')],
            retains: [new RetainFact('va au garage chaque SEMAINE.', 'Encore.', FactCertainty::Probable, [self::note('n-2')])],
        ), [$a->id => $a->statement, $b->id => $b->statement]);

        self::assertSame([], $outcome->merged);
        self::assertSame([], $outcome->retained);
        self::assertStringContainsString('déjà écarté cette réunion', implode(' ', $outcome->refused));
        self::assertStringContainsString('ne revient pas', implode(' ', $outcome->refused));
    }

    public function testAFactWhoseSourceTurnedSecretKeepsItsProofSoItStaysWithheld(): void
    {
        $a = $this->retained('Le portail a un code.', 'n-3', '2026-12-01');
        $b = $this->retained('Le portail se ferme à clé.', 'n-1', '2026-12-02');
        $this->secret[] = 'n-3';

        $outcome = $this->revision()->apply('anne', new RevisionVerdict(merges: [new MergeFacts([$a->id, $b->id], 'Le portail se ferme.', 'Redits.')]), [$a->id => $a->statement, $b->id => $b->statement]);

        self::assertTrue($outcome->merged[0]['kept']->restsOn('note', 'n-3'), 'la preuve devenue secrète suit le fait, qui reste écarté de ce qui se relit');
    }

    public function testFilingAFactDoesNotCountAsAChange(): void
    {
        $fact = $this->retained('Va au garage.', 'n-1', '2026-12-01');

        $outcome = $this->revision(bounds: new RevisionBounds(changes: 0))->apply('anne', new RevisionVerdict(filings: [new FileFact($fact->id, 'voiture')]), []);

        self::assertSame('voiture', $outcome->filed[0]->topic);
        self::assertSame(0, $outcome->changes());
    }

    public function testAnotherAccountsFactIsNeverTouched(): void
    {
        $paul = Fact::retained('0193f1a0-0000-7000-8000-0000000000bb', MemoryScope::Person, 'paul', null, 'paul', 'Aime le vélo.', 'Une note.', FactCertainty::Probable, [self::proof('n-1')], FactOrigin::Assistant, $this->clock->now());
        $this->facts->save($paul);

        $outcome = $this->revision()->apply('anne', new RevisionVerdict(changes: [new CloseFact($paul->id, 'Faux.')], filings: [new FileFact($paul->id, 'sport')]), []);

        self::assertSame([], $outcome->closed);
        self::assertSame([], $outcome->filed);
        $untouched = $this->facts->get($paul->id);
        self::assertNotNull($untouched);
        self::assertSame(FactStatus::Active, $untouched->status);
        self::assertFalse($untouched->isClosed());
    }

    private function revision(?GestureQuota $quota = null, RevisionBounds $bounds = new RevisionBounds()): FactRevision
    {
        $notes = &$this->notes;
        $secret = &$this->secret;
        $kinds = $this->kinds;

        $resolver = new class($notes, $secret, $kinds) implements EvidenceResolver {
            /**
             * @param array<string, string> $notes
             * @param list<string>          $secret
             */
            public function __construct(private array &$notes, private array &$secret, private EvidenceKinds $kinds)
            {
            }

            public function resolve(string $account, EvidenceReference $reference): ?Evidence
            {
                if ('note' !== $reference->kind) {
                    return $this->kinds->proof($reference->kind, (string) $reference->text, $reference->source);
                }

                $text = $this->notes[(string) $reference->source] ?? null;

                return null === $text ? null : new Evidence('note', $text, $reference->source, Reliability::Life);
            }

            public function withholds(string $account, Evidence $proof): bool
            {
                return 'note' === $proof->kind && \in_array($proof->source, $this->secret, true);
            }
        };

        return new FactRevision($this->facts, $this->kinds, $this->clock, $resolver, $quota, $bounds);
    }

    private function quota(int $max): GestureQuota
    {
        $store = new InMemorySettingsStore();
        $store->add(new SettingsVersion('v1', $this->clock->now(), 'test', null, SettingsSchema::normalize([
            'currency' => 'USD',
            'zones' => ['default' => 'any'],
            'roles' => ['light' => ['model' => 'm'], 'standard' => ['model' => 'm'], 'strong' => ['model' => 'm']],
            'models' => ['m' => ['platform' => 'mock', 'family' => 'gemini', 'prices' => [['since' => '2026-01-01', 'currency' => 'USD', 'input' => 1.0, 'output' => 10.0]]]],
            'ceilings' => ['gestures' => [RevisionBounds::PERSON_CHANGES => ['max' => $max, 'hours' => 24]]],
        ])));

        return new GestureQuota(new InMemoryGestures(), $store, $this->clock);
    }

    private function mine(string $statement, string $at = '2026-12-10'): Fact
    {
        $fact = Fact::retained('0193f1a0-0000-7000-8000-'.substr(md5($statement), 0, 12), MemoryScope::Person, 'anne', null, 'anne', $statement, 'Écrite par la personne.', FactCertainty::Sure, [Evidence::said($statement)], FactOrigin::Person, new \DateTimeImmutable($at));
        $this->facts->save($fact);

        return $fact;
    }

    private function retained(string $statement, string $note, string $at): Fact
    {
        $fact = Fact::retained('0193f1a0-0000-7000-8000-'.substr(md5($statement), 0, 12), MemoryScope::Person, 'anne', null, 'anne', $statement, 'Vu dans une note.', FactCertainty::Probable, [self::proof($note)], FactOrigin::Assistant, new \DateTimeImmutable($at));
        $this->facts->save($fact);

        return $fact;
    }

    private static function note(string $id): EvidenceReference
    {
        return new EvidenceReference('note', $id, null);
    }

    private static function proof(string $id): Evidence
    {
        return new Evidence('note', 'La note '.$id.'.', $id, Reliability::Life);
    }
}
