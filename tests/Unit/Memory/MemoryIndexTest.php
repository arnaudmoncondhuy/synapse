<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit\Memory;

use ArnaudMoncondhuy\Synapse\Evidence;
use ArnaudMoncondhuy\Synapse\Fact;
use ArnaudMoncondhuy\Synapse\FactCertainty;
use ArnaudMoncondhuy\Synapse\FactOrigin;
use ArnaudMoncondhuy\Synapse\Memory\ChunkText;
use ArnaudMoncondhuy\Synapse\Memory\FactUpkeep;
use ArnaudMoncondhuy\Synapse\Memory\MemoryIndex;
use ArnaudMoncondhuy\Synapse\MemoryChunk;
use ArnaudMoncondhuy\Synapse\MemoryScope;
use ArnaudMoncondhuy\Synapse\Reliability;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryCallLog;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryFacts;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryMemoryChunks;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\ThemedEmbeddings;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class MemoryIndexTest extends TestCase
{
    private MockClock $clock;

    private InMemoryMemoryChunks $chunks;

    private ThemedEmbeddings $sense;

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-12-21 03:15:00');
        $this->chunks = new InMemoryMemoryChunks();
        $this->sense = new ThemedEmbeddings();
    }

    public function testOnlyWhatChangedIsKeptAgainAndOnlyItsSenseIsComputedAgain(): void
    {
        $first = $this->index()->refresh('anne', [self::note('n-1', 'Vidange jeudi.'), self::note('n-2', 'Pneus vendredi.')]);

        self::assertSame([2, 0, 2], [$first->kept, $first->forgotten, $first->sensed]);
        self::assertSame('gemini-embedding-2', $this->chunks->modelOf('anne', 'note|n-1|0'));

        $sent = \count($this->sense->sent);
        $second = $this->index()->refresh('anne', [self::note('n-1', 'Vidange jeudi.'), self::note('n-2', 'Pneus samedi.')]);

        self::assertSame([1, 0, 1], [$second->kept, $second->forgotten, $second->sensed]);
        self::assertCount($sent + 1, $this->sense->sent, 'une seule empreinte se paie : celle de ce qui a changé');
    }

    public function testAnEmptyChunkIsNeverKept(): void
    {
        $pass = $this->index()->refresh('anne', [self::note('n-1', '   '), self::note('n-2', 'Pneus vendredi.')]);

        self::assertSame(1, $pass->kept);
        self::assertSame(['chunks' => 1, 'sensed' => 1, 'awaiting' => 0], $this->chunks->counts('anne'));
    }

    public function testWhatNoLongerExistsIsForgotten(): void
    {
        $this->index()->refresh('anne', [self::note('n-1', 'Vidange jeudi.'), self::note('n-2', 'Pneus vendredi.')]);

        self::assertSame(1, $this->index()->refresh('anne', [self::note('n-2', 'Pneus vendredi.')])->forgotten);
        self::assertSame(1, $this->chunks->counts('anne')['chunks']);
    }

    public function testSensesWaitForTheNextPassWhenTheProviderFailsOrACeilingIsReached(): void
    {
        $this->sense->failing = true;
        $pass = $this->index()->refresh('anne', [self::note('n-1', 'Vidange jeudi.')]);

        self::assertSame([1, 0], [$pass->kept, $pass->sensed]);
        self::assertSame(1, $this->chunks->counts('anne')['awaiting']);

        $this->sense->failing = false;
        self::assertSame(1, $this->index()->sense('anne'), 'le passage suivant rattrape');

        $log = new InMemoryCallLog();
        $capped = new MemoryIndex($this->chunks, $this->sense->embeddings($this->clock, $log, daily: 0.0), ThemedEmbeddings::DIMENSIONS);
        $capped->refresh('anne', [self::note('n-1', 'Vidange jeudi.'), self::note('n-3', 'Four à nettoyer.')]);
        self::assertSame(1, $this->chunks->counts('anne')['awaiting']);
    }

    public function testWithoutAPurposeTheMemoryIsSearchedByWordsAlone(): void
    {
        $pass = new MemoryIndex($this->chunks)->refresh('anne', [self::note('n-1', 'Vidange jeudi.')]);

        self::assertSame([1, 0], [$pass->kept, $pass->sensed]);
        self::assertSame([], $this->sense->sent);
    }

    public function testAChunkOfTextLeavesWithoutItsSecrets(): void
    {
        $text = ChunkText::safe("Code de la banque :\n\n   mot de passe : Hx9!kL2#qZ");

        self::assertStringNotContainsString('Hx9!kL2#qZ', $text);
        self::assertCount(3, ChunkText::parts(str_repeat('Une phrase de la note. ', 600), 6000));
    }

    public function testASourceErasedForGoodLeavesItsTextInNoProofClosedFactsIncluded(): void
    {
        $facts = new InMemoryFacts();
        $at = new \DateTimeImmutable('2026-12-01');
        $open = Fact::retained('0193f1a0-0000-7000-8000-000000000301', MemoryScope::Person, 'anne', null, 'anne', 'Va au garage jeudi.', 'Une note.', FactCertainty::Probable, [new Evidence('note', 'Garage jeudi, code 4512.', 'n-1', Reliability::Life)], FactOrigin::Assistant, $at);
        $closed = Fact::retained('0193f1a0-0000-7000-8000-000000000302', MemoryScope::Person, 'anne', null, 'anne', 'Va au garage mardi.', 'Une note.', FactCertainty::Probable, [new Evidence('note', 'Garage mardi, code 4512.', 'n-1', Reliability::Life)], FactOrigin::Assistant, $at)->closed('Plus vrai.', $at);
        $facts->save($open);
        $facts->save($closed);

        $changed = new FactUpkeep($facts)->sourceErased('anne', 'note', 'n-1');

        self::assertCount(2, $changed);
        $stillOpen = $facts->get($open->id);
        $stillClosed = $facts->get($closed->id);
        self::assertNotNull($stillOpen);
        self::assertNotNull($stillClosed);
        self::assertSame('', $stillOpen->evidence[0]->text);
        self::assertSame('', $stillClosed->evidence[0]->text);
        self::assertTrue($stillClosed->restsOn('note', 'n-1'), 'la preuve garde qu\'elle a existé');
    }

    public function testASourceIdentifierThatWouldNeverBeErasedIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new MemoryChunk('note', 'a|b', 0, new \DateTimeImmutable('2026-12-10'), 'Note', 'Texte');
    }

    private function index(): MemoryIndex
    {
        return new MemoryIndex($this->chunks, $this->sense->embeddings($this->clock), ThemedEmbeddings::DIMENSIONS);
    }

    private static function note(string $id, string $text): MemoryChunk
    {
        return new MemoryChunk('note', $id, 0, new \DateTimeImmutable('2026-12-10 09:00'), 'Note '.$id, $text);
    }
}
