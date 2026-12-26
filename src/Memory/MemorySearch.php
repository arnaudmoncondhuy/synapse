<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Memory;

use ArnaudMoncondhuy\Synapse\CeilingReached;
use ArnaudMoncondhuy\Synapse\ChunkQuery;
use ArnaudMoncondhuy\Synapse\EmbeddingMismatch;
use ArnaudMoncondhuy\Synapse\EvidenceResolver;
use ArnaudMoncondhuy\Synapse\Fact;
use ArnaudMoncondhuy\Synapse\FactMemories;
use ArnaudMoncondhuy\Synapse\Facts;
use ArnaudMoncondhuy\Synapse\FactStatus;
use ArnaudMoncondhuy\Synapse\MemoryChunk;
use ArnaudMoncondhuy\Synapse\MemoryChunks;
use ArnaudMoncondhuy\Synapse\MemoryEmbeddings;
use ArnaudMoncondhuy\Synapse\MemoryHit;
use ArnaudMoncondhuy\Synapse\MemorySources;
use ArnaudMoncondhuy\Synapse\MemoryWords;
use ArnaudMoncondhuy\Synapse\SecretMask;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Cherche dans la mémoire d'un compte : par les mots, et par le sens quand l'empreinte de la
 * recherche se calcule ({@see MemoryEmbeddings} : par défaut la porte), les deux classements
 * fusionnés. Ne rend que ce que la personne a le droit de lire ({@see MemorySources::readable()}),
 * une seule fois par chose trouvée, et revérifié à la source avant de sortir : ce que la source ne
 * montre plus, un fait écarté, une note oubliée ou un fait qui s'appuie sur une source qui ne se
 * confie plus ne ressortent pas, même avant le prochain rangement. Un fait fermé pour une autre
 * raison ressort : son histoire se cherche, et se dit toujours comme telle.
 *
 * Une recherche qui contient un secret ne part pas chez le fournisseur des empreintes ; une
 * empreinte qui ne se calcule pas (plafond atteint, fournisseur en panne, empreinte d'une autre
 * longueur que celle rangée) laisse chercher par les mots seuls.
 */
final readonly class MemorySearch
{
    /** Combien de résultats au plus. */
    public const int MAX = 30;

    /** Le plus long texte de recherche envoyé pour son empreinte : au-delà, une recherche énorme userait le plafond pour rien. */
    public const int MAX_SENSE = 1000;

    /**
     * @param ?MemoryEmbeddings $embeddings ce qui calcule l'empreinte d'une recherche ; nul : par les mots seuls
     * @param int               $dimensions la longueur d'empreinte rangée, qui se compare
     * @param ?string           $favoured   une sorte de source qui garde au moins une place sur trois dans le classement mêlé, tant qu'il en reste qui répondent
     */
    public function __construct(
        private MemoryChunks $chunks,
        private MemorySources $sources,
        private Facts $facts,
        private ClockInterface $clock,
        private ?MemoryEmbeddings $embeddings = null,
        private int $dimensions = 3072,
        private ?EvidenceResolver $resolver = null,
        private ?string $favoured = null,
        private LoggerInterface $logger = new NullLogger(),
        private FactChunks $factChunks = new FactChunks(),
    ) {
    }

    /**
     * @param list<string>|null $sources seulement ces sortes de sources ; toutes celles que la personne lit, sans
     * @param ?int              $days    seulement ce qui date de ces derniers jours
     * @param bool              $bySense faux pour chercher par les mots seuls
     *
     * @return list<MemoryHit>
     */
    public function search(string $account, string $query, ?array $sources = null, ?int $days = null, int $limit = 15, bool $bySense = true): array
    {
        $query = trim($query);
        $allowed = $this->allowed($sources);

        if ('' === $query || [] === $allowed) {
            return [];
        }

        $since = null === $days ? null : $this->clock->now()->modify(\sprintf('-%d days', max(1, min(3650, $days))));
        $limit = max(1, min(self::MAX, $limit));
        $words = MemoryWords::of($query);
        $vector = $bySense ? $this->sense($account, $query) : null;

        if ([] === $words && null === $vector) {
            return [];
        }

        // Un peu plus que demandé : ce qui ne se montre plus, et les autres morceaux d'une même
        // chose, laissent leur place aux suivants.
        $found = self::unique($this->stillShown($account, $this->chunks->search($account, new ChunkQuery($words, $vector, $this->dimensions, $allowed, $since, 2 * $limit + 10))));

        if (null === $this->favoured || !\in_array($this->favoured, $allowed, true) || [$this->favoured] === $allowed) {
            return \array_slice($found, 0, $limit);
        }

        $favoured = self::unique($this->stillShown($account, $this->chunks->search($account, new ChunkQuery($words, $vector, $this->dimensions, [$this->favoured], $since, $limit + 10))));

        return self::withFavoured($found, self::answering($favoured, \array_slice($found, 0, $limit)), $limit, $this->favoured);
    }

    /**
     * La recherche pendant la frappe : par les mots seuls, sans que rien ne parte chez le
     * fournisseur ; tous les mots doivent répondre, le dernier comme un début de mot. Les sortes
     * nommées d'abord passent devant les autres.
     *
     * @param list<string> $first
     *
     * @return list<MemoryHit>
     */
    public function asTyped(string $account, string $query, int $limit = 6, array $first = []): array
    {
        $words = MemoryWords::of($query);
        $allowed = $this->allowed(null);

        if ([] === $words || [] === $allowed) {
            return [];
        }

        $ahead = array_values(array_intersect($allowed, $first));
        $rest = array_values(array_diff($allowed, $ahead));
        $found = [];

        foreach (array_filter([$ahead, $rest]) as $sources) {
            $found = [...$found, ...$this->stillShown($account, $this->chunks->search($account, new ChunkQuery($words, null, $this->dimensions, $sources, null, $limit + 10, typed: true)))];
        }

        return \array_slice(self::unique($found), 0, max(1, $limit));
    }

    /**
     * Les sortes de sources où l'on cherche : celles demandées que la mémoire connaît et que la
     * personne lit.
     *
     * @param list<string>|null $sources
     *
     * @return list<string>
     */
    public function allowed(?array $sources): array
    {
        $labels = $this->sources->labels();

        return array_values(array_filter(
            array_unique($sources ?? array_map('strval', array_keys($labels))),
            fn (string $source): bool => isset($labels[$source]) && $this->sources->readable($source),
        ));
    }

    /**
     * Les résultats de la sorte favorisée qui répondent vraiment : trouvés par leurs mots, ou au
     * moins aussi proches par le sens que le moins proche des résultats qu'ils déplaceraient. La
     * recherche par le sens rend toujours les plus proches, même sans aucun rapport : sans cette
     * borne, n'importe lequel prendrait la première place.
     *
     * @param list<MemoryHit> $favoured
     * @param list<MemoryHit> $shown
     *
     * @return list<MemoryHit>
     */
    public static function answering(array $favoured, array $shown): array
    {
        $nears = array_values(array_filter(array_map(static fn (MemoryHit $hit): ?float => $hit->near, $shown), static fn (?float $near): bool => null !== $near));
        $bar = [] === $nears ? null : max($nears);

        return array_values(array_filter($favoured, static fn (MemoryHit $hit): bool => $hit->byWords || (null !== $bar && null !== $hit->near && $hit->near <= $bar)));
    }

    /**
     * Le classement mêlé, où la sorte favorisée a au moins une place sur trois (la 1re, la 4e, la
     * 7e… au plus tard) tant qu'il en reste qui répondent ; un résultat déjà bien placé compte.
     *
     * @param list<MemoryHit> $found
     * @param list<MemoryHit> $favoured
     *
     * @return list<MemoryHit>
     */
    public static function withFavoured(array $found, array $favoured, int $limit, string $source): array
    {
        /** @var array<string, true> $taken */
        $taken = [];
        $first = static function (array $hits) use (&$taken): ?MemoryHit {
            foreach ($hits as $hit) {
                if (!isset($taken[$hit->thing()])) {
                    return $hit;
                }
            }

            return null;
        };
        $out = [];
        $count = 0;

        while (\count($out) < $limit) {
            $owed = intdiv(\count($out), 3) + 1 > $count;
            $next = ($owed ? $first($favoured) : null) ?? $first($found) ?? $first($favoured);

            if (null === $next) {
                break;
            }

            $taken[$next->thing()] = true;
            $out[] = $next;
            $count += $source === $next->source ? 1 : 0;
        }

        return $out;
    }

    /**
     * Une seule ligne par chose trouvée, son meilleur morceau.
     *
     * @param list<MemoryHit> $hits
     *
     * @return list<MemoryHit>
     */
    private static function unique(array $hits): array
    {
        $seen = [];
        $unique = [];

        foreach ($hits as $hit) {
            if (!isset($seen[$hit->thing()])) {
                $seen[$hit->thing()] = true;
                $unique[] = $hit;
            }
        }

        return $unique;
    }

    /**
     * Les résultats que leur source montre encore, dans leur ordre ; un fait fermé s'y lit comme fermé.
     *
     * @param list<MemoryHit> $hits
     *
     * @return list<MemoryHit>
     */
    private function stillShown(string $account, array $hits): array
    {
        $ids = [];

        foreach ($hits as $hit) {
            $ids[$hit->source][$hit->sourceId] = true;
        }

        $shown = [];
        $closed = [];

        foreach ($ids as $source => $listed) {
            $listed = array_map('strval', array_keys($listed));

            if (MemoryChunk::FACT === $source) {
                foreach ($listed as $id) {
                    $fact = $this->facts->get($id);

                    if (null !== $fact && $fact->belongsTo($account) && FactStatus::Rejected !== $fact->status && FactMemories::FORGOTTEN !== $fact->closedWhy && !$this->withheld($account, $fact)) {
                        $shown[$source][$id] = true;
                        $closed[$id] = $fact->isClosed() ? $fact : null;
                    }
                }

                continue;
            }

            foreach ($this->sources->shown($account, $source, $listed) as $id) {
                $shown[$source][$id] = true;
            }
        }

        $kept = [];

        foreach ($hits as $hit) {
            if (isset($shown[$hit->source][$hit->sourceId])) {
                $fact = MemoryChunk::FACT === $hit->source ? $closed[$hit->sourceId] ?? null : null;
                $kept[] = null === $fact ? $hit : $this->asHistory($hit, $fact);
            }
        }

        return $kept;
    }

    /**
     * Le morceau d'un fait fermé. Rangé avant la fermeture, il dirait encore le fait comme vrai : il
     * se refait alors d'après le fait d'aujourd'hui.
     */
    private function asHistory(MemoryHit $hit, Fact $fact): MemoryHit
    {
        $closedAt = $fact->closedAt?->getTimestamp() ?? 0;

        // Revu et fermé dans la même seconde, un fait donne la même date à ses deux morceaux.
        if ($hit->at->getTimestamp() >= $closedAt && $fact->updatedAt->getTimestamp() < $closedAt) {
            return $hit;
        }

        $chunks = $this->factChunks->of($fact);
        $chunk = $chunks[$hit->part] ?? $chunks[0];

        return new MemoryHit($hit->source, $hit->sourceId, $chunk->part, $chunk->at, $chunk->title, $chunk->text, $hit->score, $hit->near, $hit->byWords);
    }

    private function withheld(string $account, Fact $fact): bool
    {
        if (null === $this->resolver) {
            return false;
        }

        foreach ($fact->evidence as $proof) {
            if ($this->resolver->withholds($account, $proof)) {
                return true;
            }
        }

        return false;
    }

    /**
     * L'empreinte de la recherche, ou rien : la recherche se fait alors par les mots seuls.
     *
     * @return list<float>|null
     */
    private function sense(string $account, string $query): ?array
    {
        // Un secret tapé dans la recherche ne part pas chez le fournisseur.
        if (null === $this->embeddings || SecretMask::contains($query)) {
            return null;
        }

        try {
            $answer = $this->embeddings->query($account, mb_substr($query, 0, self::MAX_SENSE));
            $vector = $answer->vectors[0];

            // Une empreinte d'une autre longueur ne se compare pas à celles rangées.
            if (\count($vector) !== $this->dimensions) {
                throw EmbeddingMismatch::length($answer->model, $this->dimensions, \count($vector));
            }
        } catch (CeilingReached) {
            $this->logger->info('L\'empreinte d\'une recherche dans la mémoire n\'est pas partie : un plafond est atteint. Recherche par les mots seuls.');

            return null;
        } catch (\Throwable $failure) {
            $this->logger->warning('L\'empreinte d\'une recherche dans la mémoire a échoué : {error}. Recherche par les mots seuls.', ['error' => $failure::class]);

            return null;
        }

        return $vector;
    }
}
