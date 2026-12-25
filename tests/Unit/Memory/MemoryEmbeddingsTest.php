<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit\Memory;

use ArnaudMoncondhuy\Synapse\CallRecord;
use ArnaudMoncondhuy\Synapse\CeilingReached;
use ArnaudMoncondhuy\Synapse\Currency;
use ArnaudMoncondhuy\Synapse\EmbeddingText;
use ArnaudMoncondhuy\Synapse\Memory\GatewayMemoryEmbeddings;
use ArnaudMoncondhuy\Synapse\Memory\MemoryIndex;
use ArnaudMoncondhuy\Synapse\Memory\MemorySearch;
use ArnaudMoncondhuy\Synapse\MemoryChunk;
use ArnaudMoncondhuy\Synapse\MemoryHit;
use ArnaudMoncondhuy\Synapse\MemorySources;
use ArnaudMoncondhuy\Synapse\Origins;
use ArnaudMoncondhuy\Synapse\Outcome;
use ArnaudMoncondhuy\Synapse\Role;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryCallLog;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryFacts;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryMemoryChunks;
use ArnaudMoncondhuy\Synapse\Testing\ScriptedMemoryEmbeddings;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\EmbeddingPurpose;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\ThemedEmbeddings;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Uid\Uuid;

/**
 * Les empreintes de la mémoire, par la porte ou par l'application : la part du plafond gardée aux
 * recherches, et ce que la mémoire refuse de ranger ou de comparer.
 */
final class MemoryEmbeddingsTest extends TestCase
{
    /** Le plafond du jour des empreintes, en millionièmes de dollar : un centime. */
    private const int CEILING = 10_000;

    private MockClock $clock;

    private InMemoryMemoryChunks $chunks;

    private InMemoryCallLog $log;

    private ThemedEmbeddings $sense;

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-12-21 03:15:00');
        $this->chunks = new InMemoryMemoryChunks();
        $this->log = new InMemoryCallLog();
        $this->sense = new ThemedEmbeddings();
    }

    public function testTheIndexLeavesAShareOfTheDailyCeilingToTheSearchesWhichKeepTheirSenseUntilTheNextDay(): void
    {
        $embeddings = $this->sense->embeddings($this->clock, $this->log, purposes: ['memory' => self::CEILING / 1_000_000]);
        $index = new MemoryIndex($this->chunks, $embeddings, ThemedEmbeddings::DIMENSIONS);

        self::assertSame(1, $index->refresh('anne', [self::note('n-1', 'Vidange de la voiture jeudi.')])->sensed, 'loin du plafond, le rangement calcule ses empreintes');

        // Un jour de rattrapage : la dépense du jour dépasse le plafond moins la part des recherches.
        $this->spend(self::CEILING * (1 - GatewayMemoryEmbeddings::SEARCH_SHARE / 2));
        $pass = $index->refresh('anne', [self::note('n-1', 'Vidange de la voiture jeudi.'), self::note('n-2', 'Le four à nettoyer.')]);

        self::assertSame([1, 0], [$pass->kept, $pass->sensed], 'la note se range, son empreinte attend : la part des recherches ne se prend pas');
        self::assertSame(1, $this->chunks->counts('anne')['awaiting']);

        $sent = \count($this->sense->sent);
        $hits = $this->search($embeddings)->search('anne', 'garage');

        self::assertCount($sent + 1, $this->sense->sent, 'la recherche, elle, calcule encore son empreinte');
        self::assertSame(['n-1'], array_map(static fn (MemoryHit $hit): string => $hit->sourceId, $hits), 'et trouve par le sens, sans mot commun');
        self::assertFalse($hits[0]->byWords);

        $this->clock->modify('+1 day');
        self::assertSame(1, $index->sense('anne'), 'le lendemain, le rangement reprend');
    }

    public function testTheShareIsAlsoKeptOnThePersonsOwnCeilingForThePurpose(): void
    {
        $embeddings = $this->sense->embeddings($this->clock, $this->log, accounts: ['purposes' => ['memory' => self::CEILING / 1_000_000]]);
        $index = new MemoryIndex($this->chunks, $embeddings, ThemedEmbeddings::DIMENSIONS);
        $this->spend(self::CEILING * 0.92, 'anne');

        self::assertSame(0, $index->refresh('anne', [self::note('n-1', 'Vidange jeudi.')])->sensed, 'Anne a presque usé son plafond : son rangement attend');
        self::assertSame(1, $index->refresh('paul', [self::note('n-1', 'Vidange jeudi.')])->sensed, 'celui de Paul ne l\'attend pas');

        try {
            $embeddings->documents('anne', [new EmbeddingText('Vidange jeudi.')]);
            self::fail('le rangement d\'Anne doit s\'arrêter avant la part des recherches');
        } catch (CeilingReached $refusal) {
            self::assertStringContainsString('Le plafond du jour de l\'usage « memory » pour cette personne est atteint hors de la part gardée', $refusal->getMessage());
        }
    }

    public function testASearchIsNotHeldByTheShareOnlyByTheCeilingItself(): void
    {
        $embeddings = $this->sense->embeddings($this->clock, $this->log, purposes: ['memory' => self::CEILING / 1_000_000]);
        $this->spend(self::CEILING * 0.99);

        self::assertCount(1, $embeddings->query('anne', 'garage')->vectors, 'tout près du plafond, une recherche part encore');

        $this->spend(self::CEILING);
        $this->expectException(CeilingReached::class);
        $embeddings->query('anne', 'garage');
    }

    public function testAShareOfZeroKeepsNothingAndAPurposeWithoutACeilingOfItsOwnKeepsNothing(): void
    {
        $this->spend(self::CEILING * 0.95);
        $none = new MemoryIndex($this->chunks, $this->sense->embeddings($this->clock, $this->log, purposes: ['memory' => self::CEILING / 1_000_000], share: 0.0), ThemedEmbeddings::DIMENSIONS);
        self::assertSame(1, $none->refresh('anne', [self::note('n-1', 'Vidange jeudi.')])->sensed);

        $free = new MemoryIndex($this->chunks, $this->sense->embeddings($this->clock, $this->log), ThemedEmbeddings::DIMENSIONS);
        self::assertSame(1, $free->refresh('paul', [self::note('n-1', 'Vidange jeudi.')])->sensed);
    }

    public function testTheEmbeddingOfASearchIsNamedInTheLogUnderWhatAskedForIt(): void
    {
        $origins = new Origins();
        $embeddings = $this->sense->embeddings($this->clock, $this->log, origins: $origins);

        $origins->during('App\\Message\\AnswerChat', static fn () => $embeddings->query('compte-7', 'le garage'));
        $embeddings->documents('compte-7', [new EmbeddingText('une note')]);

        [$search, $document] = $this->log->records();
        self::assertSame([GatewayMemoryEmbeddings::SEARCH_ORIGIN, 'App\\Message\\AnswerChat'], [$search->origin, $search->originParent]);
        self::assertNull($document->origin, 'ranger n\'est pas chercher');
    }

    public function testASearchShareOutsideZeroAndOneIsRefused(): void
    {
        try {
            $this->sense->embeddings($this->clock, $this->log, share: 1.5);
            self::fail('une part hors de 0 et 1 ne doit pas se prendre');
        } catch (\InvalidArgumentException $refusal) {
            self::assertStringContainsString('entre 0 et 1', $refusal->getMessage());
        }
    }

    public function testAnEmbeddingOfAnotherLengthThanTheMemoryKeepsIsNeitherKeptNorCompared(): void
    {
        $longer = new ScriptedMemoryEmbeddings(ThemedEmbeddings::DIMENSIONS * 2);
        $pass = new MemoryIndex($this->chunks, $longer, ThemedEmbeddings::DIMENSIONS)->refresh('anne', [self::note('n-1', 'Vidange jeudi.')]);

        self::assertSame([1, 0], [$pass->kept, $pass->sensed], 'la table refuserait la ligne : l\'empreinte ne se range pas, le morceau attend');
        self::assertSame(1, $this->chunks->counts('anne')['awaiting']);

        $hits = $this->search($longer)->search('anne', 'vidange');
        self::assertSame(['vidange'], \array_slice($longer->sent, -1), 'l\'empreinte de la recherche est partie');
        self::assertCount(1, $hits);
        self::assertTrue($hits[0]->byWords, 'mais elle ne se compare pas : la recherche se fait par les mots');
        self::assertNull($hits[0]->near);
    }

    private function spend(float $micros, ?string $account = null): void
    {
        $micros = (int) round($micros);
        $this->log->record(new CallRecord(Uuid::v7()->toRfc4122(), EmbeddingPurpose::Memory->value, Role::Embedding, 'gemini-embedding-2', 'global', $this->clock->now(), 300, Outcome::Answered, 1000, 0, 0, 0, 0, 0, $micros, Currency::Usd, $micros, Currency::Usd, null, $account, null, null));
    }

    private function search(GatewayMemoryEmbeddings|ScriptedMemoryEmbeddings $embeddings): MemorySearch
    {
        $sources = new class implements MemorySources {
            public function labels(): array
            {
                return ['note' => 'note'];
            }

            public function readable(string $source): bool
            {
                return true;
            }

            public function shown(string $account, string $source, array $ids): array
            {
                return $ids;
            }

            public function outside(string $source): bool
            {
                return false;
            }
        };

        return new MemorySearch($this->chunks, $sources, new InMemoryFacts(), $this->clock, $embeddings, ThemedEmbeddings::DIMENSIONS);
    }

    private static function note(string $id, string $text): MemoryChunk
    {
        return new MemoryChunk('note', $id, 0, new \DateTimeImmutable('2026-12-10 09:00'), 'Note', $text);
    }
}
