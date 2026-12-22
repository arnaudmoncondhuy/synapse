<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit\Testing;

use ArnaudMoncondhuy\Synapse\CeilingReached;
use ArnaudMoncondhuy\Synapse\EmbeddingText;
use ArnaudMoncondhuy\Synapse\Memory\MemoryIndex;
use ArnaudMoncondhuy\Synapse\Memory\MemorySearch;
use ArnaudMoncondhuy\Synapse\MemoryChunk;
use ArnaudMoncondhuy\Synapse\MemoryHit;
use ArnaudMoncondhuy\Synapse\MemorySources;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryFacts;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryMemoryChunks;
use ArnaudMoncondhuy\Synapse\Testing\ScriptedMemoryEmbeddings;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class ScriptedMemoryEmbeddingsTest extends TestCase
{
    public function testTheSameTextAlwaysGivesTheSameEmbeddingOfTheLengthAskedAndSharedWordsBringTextsCloser(): void
    {
        $double = new ScriptedMemoryEmbeddings(64);
        $garage = $double->query('anne', 'Vidange au garage')->vectors[0];

        self::assertCount(64, $garage);
        self::assertSame($garage, ScriptedMemoryEmbeddings::vector('Vidange au garage', 64));
        self::assertEqualsWithDelta(1.0, sqrt(array_sum(array_map(static fn (float $x): float => $x * $x, $garage))), 1e-9);
        self::assertSame(ScriptedMemoryEmbeddings::vector('VIDANGE éte', 64), ScriptedMemoryEmbeddings::vector('vidange ete', 64), 'ni les accents ni la casse ne comptent');
        self::assertGreaterThan(self::cosine($garage, ScriptedMemoryEmbeddings::vector('Recette du gâteau', 64)), self::cosine($garage, ScriptedMemoryEmbeddings::vector('La vidange est faite', 64)));
        self::assertCount(3072, new ScriptedMemoryEmbeddings()->query('anne', 'x')->vectors[0], 'par défaut, la longueur de synapse.memory.dimensions');
    }

    public function testItKeepsWhatWasSentAndRendersOneEmbeddingPerTextInOrder(): void
    {
        $double = new ScriptedMemoryEmbeddings(16);
        $answer = $double->documents('anne', [new EmbeddingText('Vidange jeudi.', 'Garage'), new EmbeddingText('Four à nettoyer.')]);
        $double->query('anne', 'vidange');

        self::assertCount(2, $answer->vectors);
        self::assertSame(ScriptedMemoryEmbeddings::MODEL, $answer->model);
        self::assertSame(ScriptedMemoryEmbeddings::vector("Garage\nVidange jeudi.", 16), $answer->vectors[0]);
        self::assertSame(["Garage\nVidange jeudi.", 'Four à nettoyer.', 'vidange'], $double->sent);
    }

    public function testItFailsLikeTheGatewayUntilItRecoversAndNothingIsSentMeanwhile(): void
    {
        $double = new ScriptedMemoryEmbeddings(16);
        $chunks = new InMemoryMemoryChunks();
        $index = new MemoryIndex($chunks, $double, 16);
        $search = new MemorySearch($chunks, self::notes(), new InMemoryFacts(), new MockClock('2026-12-22 10:00'), $double, 16);

        $double->reachCeiling();
        self::assertSame(0, $index->refresh('anne', [new MemoryChunk('note', 'n-1', 0, new \DateTimeImmutable('2026-12-10'), 'Garage', 'Vidange jeudi.')])->sensed, 'un plafond atteint : le rangement attend');
        self::assertSame(['n-1'], array_map(static fn (MemoryHit $hit): string => $hit->sourceId, $search->search('anne', 'vidange')), 'la recherche se fait par les mots');

        $double->breakDown();
        self::assertSame(0, $index->sense('anne'), 'une panne : le rangement attend aussi');
        self::assertSame([], $double->sent, 'rien n\'est parti');

        try {
            $double->query('anne', 'vidange');
            self::fail('une panne se lève');
        } catch (\RuntimeException $failure) {
            self::assertNotInstanceOf(CeilingReached::class, $failure);
        }

        $double->recover();
        self::assertSame(1, $index->sense('anne'), 'revenu, le rangement rattrape');
        self::assertNotNull($search->search('anne', 'vidange')[0]->near, 'la recherche reprend le sens');
    }

    private static function notes(): MemorySources
    {
        return new class implements MemorySources {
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
    }

    /**
     * @param list<float> $a
     * @param list<float> $b
     */
    private static function cosine(array $a, array $b): float
    {
        return array_sum(array_map(static fn (float $x, float $y): float => $x * $y, $a, $b));
    }
}
