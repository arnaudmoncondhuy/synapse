<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit\Memory;

use ArnaudMoncondhuy\Synapse\Evidence;
use ArnaudMoncondhuy\Synapse\EvidenceReference;
use ArnaudMoncondhuy\Synapse\EvidenceResolver;
use ArnaudMoncondhuy\Synapse\Fact;
use ArnaudMoncondhuy\Synapse\FactCertainty;
use ArnaudMoncondhuy\Synapse\FactMemories;
use ArnaudMoncondhuy\Synapse\FactOrigin;
use ArnaudMoncondhuy\Synapse\Memory\FactChunks;
use ArnaudMoncondhuy\Synapse\Memory\MemoryIndex;
use ArnaudMoncondhuy\Synapse\Memory\MemorySearch;
use ArnaudMoncondhuy\Synapse\MemoryChunk;
use ArnaudMoncondhuy\Synapse\MemoryHit;
use ArnaudMoncondhuy\Synapse\MemoryScope;
use ArnaudMoncondhuy\Synapse\MemorySources;
use ArnaudMoncondhuy\Synapse\Reliability;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryCallLog;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryFacts;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryMemoryChunks;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\ThemedEmbeddings;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class MemorySearchTest extends TestCase
{
    private MockClock $clock;

    private InMemoryMemoryChunks $chunks;

    private InMemoryFacts $facts;

    private ThemedEmbeddings $sense;

    /** @var list<string> les notes que l'application ne montre plus */
    private array $hidden = [];

    /** @var list<string> les sortes que la personne ne lit pas */
    private array $unreadable = [];

    /** @var list<string> les notes devenues secrètes, que les faits ne doivent plus redire */
    private array $withheld = [];

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-12-21 10:00:00');
        $this->chunks = new InMemoryMemoryChunks();
        $this->facts = new InMemoryFacts();
        $this->sense = new ThemedEmbeddings();
    }

    public function testTheMemoryIsSearchedByWordsAndBySenseAtOnce(): void
    {
        $this->keep('anne', [
            self::note('n-1', 'Pneus', 'Changer les pneus avant l\'hiver.'),
            self::note('n-2', 'Recette', 'Le gâteau de mamie : 200 g de beurre.'),
            self::note('n-3', 'Rendez-vous', 'Vidange de la voiture jeudi.'),
        ]);

        $hits = $this->search()->search('anne', 'garage');

        self::assertSame(['n-1', 'n-3'], \array_slice(self::ids($hits), 0, 2), 'aucun mot commun : le sens les trouve');

        $byWords = $this->search()->search('anne', 'beurre', bySense: false);
        self::assertSame(['n-2'], self::ids($byWords));
        self::assertTrue($byWords[0]->byWords);
    }

    public function testAccentsAndCaseDoNotMatterToTheWords(): void
    {
        $this->keep('anne', [self::note('n-1', 'Échéance', 'Payer les impôts avant le 15.')]);

        self::assertSame(['n-1'], self::ids($this->search()->search('anne', 'ECHEANCE impots', bySense: false)));
    }

    public function testASearchThatHoldsASecretNeverLeavesForTheProvider(): void
    {
        $this->keep('anne', [self::note('n-1', 'Banque', 'Mot de passe de la banque dans le coffre.')]);
        $sent = \count($this->sense->sent);

        $hits = $this->search()->search('anne', 'banque mot de passe : Hx9!kL2#qZ');

        self::assertCount($sent, $this->sense->sent, 'la recherche ne part pas chez le fournisseur des empreintes');
        self::assertSame(['n-1'], self::ids($hits), 'elle se fait par les mots seuls');
    }

    public function testAProviderThatFailsLeavesTheSearchToTheWords(): void
    {
        $this->keep('anne', [self::note('n-1', 'Garage', 'Vidange jeudi.')]);
        $this->sense->failing = true;

        self::assertSame(['n-1'], self::ids($this->search()->search('anne', 'vidange')));
    }

    public function testEveryResultIsCheckedAgainItsSourceBeforeItIsShown(): void
    {
        $this->keep('anne', [self::note('n-1', 'Garage', 'Vidange jeudi.'), self::note('n-2', 'Garage', 'Pneus jeudi.')]);
        $this->hidden[] = 'n-1';

        self::assertSame(['n-2'], self::ids($this->search()->search('anne', 'jeudi', bySense: false)), 'une note devenue secrète ne ressort pas avant le prochain rangement');
    }

    public function testOnlyWhatThePersonMayReadIsSearched(): void
    {
        $this->keep('anne', [self::note('n-1', 'Garage', 'Vidange jeudi.'), new MemoryChunk('mail', 'm-1', 0, $this->clock->now(), 'Garage Dupont', 'Votre vidange est prévue jeudi.')]);
        $this->unreadable[] = 'mail';

        self::assertSame(['n-1'], self::ids($this->search()->search('anne', 'vidange')));
        self::assertSame([], $this->search()->search('anne', 'vidange', ['mail']));
    }

    public function testAnAccountNeverFindsWhatAnotherOneKeeps(): void
    {
        $this->keep('paul', [self::note('n-9', 'Garage', 'Vidange jeudi.')]);

        self::assertSame([], $this->search()->search('anne', 'vidange'));
    }

    public function testTheFactsOfThePackageAreCheckedByThePackageAndAClosedFactIsStillFound(): void
    {
        $at = new \DateTimeImmutable('2026-12-01 09:00');
        $kept = $this->fact('0193f1a0-0000-7000-8000-000000000101', 'Fait réviser sa voiture chez Dupont.', $at);
        $closed = $this->fact('0193f1a0-0000-7000-8000-000000000102', 'Habite rue des Lilas.', $at)->closed('A déménagé.', $at);
        $rejected = $this->fact('0193f1a0-0000-7000-8000-000000000103', 'Aime le garage rock.', $at)->rejected($at);
        $withheld = $this->fact('0193f1a0-0000-7000-8000-000000000104', 'Sa voiture est une Clio.', $at, 'n-7');
        $this->withheld[] = 'n-7';

        foreach ([$kept, $closed, $rejected, $withheld] as $fact) {
            $this->facts->save($fact);
        }

        $chunks = new FactChunks('Europe/Paris');
        $this->keep('anne', [...$chunks->ofAll([$kept, $closed, $withheld]), ...$chunks->of($rejected)]);
        self::assertSame([], $chunks->of($rejected), 'un fait écarté n\'entre pas dans la mémoire');

        // L'application écarte le fait après le rangement : la recherche le revérifie.
        $this->facts->save($kept->rejected($at));

        self::assertSame([], self::ids($this->search()->search('anne', 'voiture', bySense: false)));

        $lilas = $this->search()->search('anne', 'Lilas', bySense: false);
        self::assertSame([$closed->id], self::ids($lilas));
        self::assertStringContainsString('qui ne vaut plus depuis le 01/12/2026 10:00 (A déménagé.)', $lilas[0]->text, 'l\'histoire d\'un fait se cherche');
    }

    public function testANoteThePersonForgotIsNoLongerFoundBeforeNorAfterTheNextFiling(): void
    {
        $at = new \DateTimeImmutable('2026-12-01 09:00');
        $note = $this->fact('0193f1a0-0000-7000-8000-000000000105', 'Habite rue des Lilas.', $at);
        $this->facts->save($note);
        $chunks = new FactChunks('Europe/Paris');
        $this->keep('anne', $chunks->of($note));
        self::assertSame([$note->id], self::ids($this->search()->search('anne', 'Lilas', bySense: false)));

        self::assertTrue(new FactMemories($this->facts)->forget($note->id, 'anne'));

        self::assertSame([], self::ids($this->search()->search('anne', 'Lilas', bySense: false)), 'son morceau d\'avant est encore rangé');
        self::assertSame([], self::ids($this->search()->asTyped('anne', 'Lilas')));
        self::assertSame([], $chunks->of($this->facts->get($note->id) ?? self::fail('la note se garde')), 'et elle ne s\'y range plus');
    }

    public function testForgettingANoteForgetsThoseThatWereMergedIntoIt(): void
    {
        $at = new \DateTimeImmutable('2026-12-01 09:00');
        [$kept, $merged, $before, $other] = array_map(fn (int $i): Fact => $this->fact('0193f1a0-0000-7000-8000-00000000020'.$i, 'Habite rue des Lilas, version '.$i.'.', $at), [1, 2, 3, 4]);
        $facts = [$kept, $merged->closed('Réunis.', $at, $kept->id), $before->closed('Réunis.', $at, $merged->id), $other->closed('A déménagé.', $at)];

        foreach ($facts as $fact) {
            $this->facts->save($fact);
        }

        $this->keep('anne', array_merge(...array_map(new FactChunks('Europe/Paris')->of(...), $facts)));
        self::assertCount(4, $this->search()->search('anne', 'Lilas', bySense: false));
        self::assertTrue(new FactMemories($this->facts)->forget($kept->id, 'anne'));
        self::assertSame([$other->id], self::ids($this->search()->search('anne', 'Lilas', bySense: false)));
        self::assertSame($kept->id, $this->facts->get($merged->id)?->replacedBy);
    }

    public function testTheFormerChunkOfAFactClosedSinceIsToldAsHistoryNeverAsWhatIsKnown(): void
    {
        $at = new \DateTimeImmutable('2026-12-01 09:00');
        $fact = $this->fact('0193f1a0-0000-7000-8000-000000000106', 'Habite rue des Lilas.', $at);
        $this->facts->save($fact);
        $this->keep('anne', new FactChunks('Europe/Paris')->of($fact));
        self::assertStringStartsWith('Ce que l\'assistant sait (', $this->search()->search('anne', 'Lilas', bySense: false)[0]->text);

        foreach ([$at->modify('+1 day'), $at] as $closedAt) {
            $this->facts->save($fact->closed('A déménagé.', $closedAt));

            foreach ([$this->search()->search('anne', 'Lilas', bySense: false), $this->search()->asTyped('anne', 'Lilas')] as $found) {
                self::assertSame([$fact->id], self::ids($found), 'son histoire se cherche');
                self::assertSame('Ce que l\'assistant croyait', $found[0]->title);
                self::assertStringContainsString('qui ne vaut plus depuis le '.$closedAt->modify('+1 hour')->format('d/m/Y H:i').' (A déménagé.)', $found[0]->text);
                self::assertEquals($closedAt, $found[0]->at);
            }
        }
    }

    public function testAFavouredKindKeepsOnePlaceInThreeWhenItAnswers(): void
    {
        $notes = array_map(static fn (int $i): MemoryChunk => self::note('n-'.$i, 'Garage '.$i, 'Vidange numéro '.$i.' au garage.'), range(1, 6));
        $at = new \DateTimeImmutable('2026-11-01');
        $fact = $this->fact('0193f1a0-0000-7000-8000-000000000201', 'Fait sa vidange chez Dupont.', $at);
        $this->facts->save($fact);
        $this->keep('anne', [...$notes, ...new FactChunks()->of($fact)]);

        self::assertNotContains(MemoryChunk::FACT, array_map(static fn (MemoryHit $hit): string => $hit->source, $this->search()->search('anne', 'garage vidange', limit: 3)));

        $hits = $this->search(favoured: MemoryChunk::FACT)->search('anne', 'garage vidange', limit: 3);

        self::assertCount(3, $hits);
        self::assertContains(MemoryChunk::FACT, array_map(static fn (MemoryHit $hit): string => $hit->source, $hits));
    }

    public function testAFavouredResultThatDoesNotAnswerTakesNoPlace(): void
    {
        $far = new MemoryHit('fact', 'f', 0, new \DateTimeImmutable(), 'Fait', 'Sans rapport.', 0.01, 0.9);
        $close = new MemoryHit('note', 'n', 0, new \DateTimeImmutable(), 'Note', 'Proche.', 0.02, 0.1);

        self::assertSame([], MemorySearch::answering([$far], [$close]));
        self::assertSame([$close], MemorySearch::withFavoured([$close], [], 3, 'fact'));
    }

    public function testTheSearchWhileTypingUsesTheWordsOnlyAndTheLastOneAsABeginning(): void
    {
        $this->keep('anne', [self::note('n-1', 'Garage', 'Vidange jeudi.'), self::note('n-2', 'Garage', 'Pneus vendredi.')]);
        $sent = \count($this->sense->sent);

        self::assertSame(['n-1'], self::ids($this->search()->asTyped('anne', 'garage vid')));
        self::assertCount($sent, $this->sense->sent, 'rien ne part pendant la frappe');
    }

    /**
     * @param iterable<MemoryChunk> $chunks
     */
    private function keep(string $account, iterable $chunks): void
    {
        new MemoryIndex($this->chunks, $this->sense->embeddings($this->clock), ThemedEmbeddings::DIMENSIONS)->refresh($account, $chunks);
    }

    private function search(?string $favoured = null): MemorySearch
    {
        $hidden = &$this->hidden;
        $unreadable = &$this->unreadable;
        $withheld = &$this->withheld;

        $sources = new class($hidden, $unreadable) implements MemorySources {
            /**
             * @param list<string> $hidden
             * @param list<string> $unreadable
             */
            public function __construct(private array &$hidden, private array &$unreadable)
            {
            }

            public function labels(): array
            {
                return ['note' => 'note', 'mail' => 'mail', 'fact' => 'fait'];
            }

            public function readable(string $source): bool
            {
                return !\in_array($source, $this->unreadable, true);
            }

            public function shown(string $account, string $source, array $ids): array
            {
                return array_values(array_diff($ids, $this->hidden));
            }

            public function outside(string $source): bool
            {
                return 'mail' === $source;
            }
        };

        $resolver = new class($withheld) implements EvidenceResolver {
            /**
             * @param list<string> $withheld
             */
            public function __construct(private array &$withheld)
            {
            }

            public function resolve(string $account, EvidenceReference $reference): ?Evidence
            {
                return null;
            }

            public function withholds(string $account, Evidence $proof): bool
            {
                return \in_array($proof->source, $this->withheld, true);
            }
        };

        return new MemorySearch($this->chunks, $sources, $this->facts, $this->clock, $this->sense->embeddings($this->clock, new InMemoryCallLog()), ThemedEmbeddings::DIMENSIONS, $resolver, $favoured);
    }

    private function fact(string $id, string $statement, \DateTimeImmutable $at, string $note = 'n-1'): Fact
    {
        return Fact::retained($id, MemoryScope::Person, 'anne', null, 'anne', $statement, 'Vu dans une note.', FactCertainty::Probable, [new Evidence('note', 'Une note.', $note, Reliability::Life)], FactOrigin::Assistant, $at);
    }

    private static function note(string $id, string $title, string $text): MemoryChunk
    {
        return new MemoryChunk('note', $id, 0, new \DateTimeImmutable('2026-12-'.str_pad((string) (10 + (int) substr($id, 2)), 2, '0', \STR_PAD_LEFT).' 09:00'), $title, $text);
    }

    /**
     * @param list<MemoryHit> $hits
     *
     * @return list<string>
     */
    private static function ids(array $hits): array
    {
        return array_map(static fn (MemoryHit $hit): string => $hit->sourceId, $hits);
    }
}
