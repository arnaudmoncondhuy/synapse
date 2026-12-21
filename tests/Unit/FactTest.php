<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit;

use ArnaudMoncondhuy\Synapse\Evidence;
use ArnaudMoncondhuy\Synapse\EvidenceKind;
use ArnaudMoncondhuy\Synapse\EvidenceKinds;
use ArnaudMoncondhuy\Synapse\Fact;
use ArnaudMoncondhuy\Synapse\FactCertainty;
use ArnaudMoncondhuy\Synapse\FactOrigin;
use ArnaudMoncondhuy\Synapse\FactRefused;
use ArnaudMoncondhuy\Synapse\FactStatus;
use ArnaudMoncondhuy\Synapse\MemoryScope;
use ArnaudMoncondhuy\Synapse\Reliability;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryFacts;
use PHPUnit\Framework\TestCase;

final class FactTest extends TestCase
{
    private const string ID = '0193f1a0-0000-7000-8000-0000000000f1';

    public function testAFactIsAsReliableAsItsBestProof(): void
    {
        $note = new Evidence('note', 'Rendez-vous au garage mardi.', 'n-1', Reliability::Life);
        $mail = new Evidence('mail', 'Votre rendez-vous est confirmé.', 'm-1', Reliability::Others);

        self::assertSame(Reliability::Life, Reliability::of([$mail, $note]));
        self::assertSame(Reliability::Person, Reliability::of([$mail, Evidence::said('Mardi, garage.')]));
        self::assertSame(Reliability::Others, Reliability::of([]), 'sans preuve, rien ne vient de la personne');
    }

    public function testWhatOnlyOthersWriteIsNeverSure(): void
    {
        $fact = self::fact(FactCertainty::Sure, [new Evidence('web', 'Le club joue le samedi.', 'https://club.example', Reliability::Others)]);

        self::assertSame(FactCertainty::Probable, $fact->certainty);
        self::assertSame(FactCertainty::Probable, $fact->revised('Le club joue le samedi matin.', 'Lu sur son site.', FactCertainty::Sure, $fact->evidence, new \DateTimeImmutable())->certainty);
        self::assertSame(Reliability::Person, $fact->confirmed(new \DateTimeImmutable())->reliability(), 'un fait que la personne confirme vient d\'elle');
    }

    public function testAFactNeedsAStatementAndOneToTenProofsBesidesThePersonsWords(): void
    {
        $proof = new Evidence('note', 'Une note.', 'n-1', Reliability::Life);

        foreach ([['', 'Parce que.', [$proof]], ['  ', 'Parce que.', [$proof]], ['Une phrase.', 'Parce que.', []], ['Une phrase.', 'Parce que.', array_fill(0, 11, $proof)]] as [$statement, $reasoning, $evidence]) {
            try {
                Fact::retained(self::ID, MemoryScope::Person, 'anne', null, 'anne', $statement, $reasoning, FactCertainty::Probable, $evidence, FactOrigin::Assistant, new \DateTimeImmutable());
                self::fail('le fait aurait dû être refusé');
            } catch (FactRefused) {
                self::addToAssertionCount(1);
            }
        }

        $words = array_fill(0, 10, $proof);
        $words[] = Evidence::said('Mes mots.');
        self::assertCount(11, Fact::retained(self::ID, MemoryScope::Person, 'anne', null, 'anne', 'Une phrase.', 'Parce que.', FactCertainty::Sure, $words, FactOrigin::Person, new \DateTimeImmutable())->evidence);
    }

    public function testAFactIdIsAUuidKeptInLowerCase(): void
    {
        self::assertSame(self::ID, self::fact(FactCertainty::Sure, [Evidence::said('Oui.')], strtoupper(self::ID))->id);

        $this->expectException(\InvalidArgumentException::class);
        self::fact(FactCertainty::Sure, [Evidence::said('Oui.')], 'note-1');
    }

    public function testClosingAFactKeepsItWithItsEndAndItsReason(): void
    {
        $at = new \DateTimeImmutable('2026-12-21 08:00');
        $fact = self::fact(FactCertainty::Sure, [Evidence::said('Habite Rouen.')]);
        $closed = $fact->closed('A déménagé.', $at);

        self::assertTrue($closed->isClosed());
        self::assertFalse($closed->isShown(), 'un fait fermé ne se relit plus');
        self::assertSame('A déménagé.', $closed->closedWhy);
        self::assertSame($fact->statement, $closed->statement, 'ce qu\'il disait se garde');
        self::assertEquals($at, $closed->closedAt);
    }

    public function testTheAssistantRevisesFreelyOnlyWhatItRetainedAlone(): void
    {
        $at = new \DateTimeImmutable();
        $own = self::fact(FactCertainty::Probable, [new Evidence('note', 'Une note.', 'n-1', Reliability::Life)], origin: FactOrigin::Assistant);

        self::assertTrue($own->revisableByAssistant());
        self::assertFalse($own->confirmed($at)->revisableByAssistant(), 'la personne l\'a confirmé');
        self::assertTrue($own->confirmed($at)->fixedByPerson());
        self::assertFalse($own->rejected($at)->revisableByAssistant(), 'la personne l\'a écarté');
        self::assertFalse($own->rejected($at)->fixedByPerson());
        self::assertFalse(self::fact(FactCertainty::Sure, [Evidence::said('Oui.')])->revisableByAssistant(), 'la personne l\'a écrit');
    }

    public function testALinkedServiceRevisesOnlyTheFactsItHoldsUntilThePersonTouchesThem(): void
    {
        $held = self::fact(FactCertainty::Sure, [Evidence::said('Oui.')], heldBy: 'agenda');

        self::assertTrue($held->revisableBy('agenda'));
        self::assertFalse($held->revisableBy('budget'));
        self::assertFalse($held->corrected('Non.', new \DateTimeImmutable())->revisableBy('agenda'), 'corrigé par la personne, il n\'est plus au service');
    }

    public function testACorrectionByThePersonKeepsTheFormerProofsWithoutShowingThem(): void
    {
        $note = new Evidence('note', 'Garage mardi.', 'n-1', Reliability::Life);
        $fact = self::fact(FactCertainty::Probable, [$note], origin: FactOrigin::Assistant);
        $corrected = $fact->corrected('Le garage est jeudi.', new \DateTimeImmutable());

        self::assertSame(FactStatus::Confirmed, $corrected->status);
        self::assertSame(FactOrigin::Person, $corrected->origin);
        self::assertSame(FactCertainty::Sure, $corrected->certainty);
        self::assertSame([EvidenceKinds::SAID], array_map(static fn (Evidence $proof): string => $proof->kind, $corrected->shown()));
        self::assertCount(1, $corrected->superseded(), 'ce qui prouvait l\'énoncé d\'avant se garde');
        self::assertSame($fact->statement, $corrected->superseded()[0]->proved);
        self::assertTrue($corrected->restsOn('note', 'n-1'), 'une source effacée doit encore retrouver le fait qui la recopiait');
    }

    public function testTheApplicationDeclaresItsKindsOfProofButNeverReplacesThePackagesOnes(): void
    {
        $kinds = EvidenceKinds::declared(['note' => ['rank' => 'life', 'source' => true, 'label' => 'Une note'], 'mail' => ['rank' => 'others', 'source' => true]]);

        self::assertSame(Reliability::Life, $kinds->proof('note', 'Garage mardi.', 'n-1')->rank);
        self::assertSame(['said', 'accepted', 'web', 'note', 'mail'], array_map(static fn (EvidenceKind $kind): string => $kind->name, $kinds->all()));

        $this->expectException(\InvalidArgumentException::class);
        EvidenceKinds::declared(['said' => ['rank' => 'others']]);
    }

    public function testAProofOfAKindThatPointsToASourceNamesIt(): void
    {
        $kinds = EvidenceKinds::declared(['note' => ['rank' => 'life', 'source' => true]]);

        foreach ([['note', null], ['web', 'ftp://ailleurs'], ['inconnue', null]] as [$kind, $source]) {
            try {
                $kinds->proof($kind, 'Un texte.', $source);
                self::fail('la preuve aurait dû être refusée');
            } catch (FactRefused) {
                self::addToAssertionCount(1);
            }
        }

        self::assertSame('https://club.example/agenda', $kinds->proof('web', 'Le club joue le samedi.', 'https://club.example/agenda')->source);
    }

    public function testAStoredProofOfAKindNoLongerDeclaredIsReadAsWrittenByOthers(): void
    {
        $proof = EvidenceKinds::declared([])->stored(['kind' => 'vieille', 'text' => 'Un texte.', 'source' => 's-1']);

        self::assertSame(Reliability::Others, $proof->rank);
        self::assertSame(['kind' => 'vieille', 'text' => 'Un texte.', 'source' => 's-1'], $proof->toArray());
    }

    public function testTheSameStatementIsFoundWhateverItsCaseAndSpacesAndARejectedFactComesFirst(): void
    {
        $facts = new InMemoryFacts();
        $at = new \DateTimeImmutable();
        $facts->save(self::fact(FactCertainty::Sure, [Evidence::said('Oui.')], statement: 'Élève des poules.'));
        $facts->save(self::fact(FactCertainty::Probable, [new Evidence('note', 'Une note.', 'n-1', Reliability::Life)], '0193f1a0-0000-7000-8000-0000000000f2', FactOrigin::Assistant, statement: 'élève  des POULES.')->rejected($at));

        self::assertSame('0193f1a0-0000-7000-8000-0000000000f2', $facts->saying('ÉLÈVE DES POULES.', 'anne')?->id);
        self::assertNull($facts->saying('Élève des poules.', 'paul'), 'un compte ne voit pas les faits d\'un autre');
    }

    /**
     * @param list<Evidence> $evidence
     */
    private static function fact(FactCertainty $certainty, array $evidence, string $id = self::ID, FactOrigin $origin = FactOrigin::Person, ?string $heldBy = null, string $statement = 'Préfère le tutoiement.'): Fact
    {
        return Fact::retained($id, MemoryScope::Person, 'anne', null, 'anne', $statement, 'Parce que.', $certainty, $evidence, $origin, new \DateTimeImmutable('2026-12-01'), heldBy: $heldBy);
    }
}
