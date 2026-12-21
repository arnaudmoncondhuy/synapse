<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Testing;

use ArnaudMoncondhuy\Synapse\ChunkQuery;
use ArnaudMoncondhuy\Synapse\MemoryChunk;
use ArnaudMoncondhuy\Synapse\MemoryChunks;
use ArnaudMoncondhuy\Synapse\MemoryHit;
use ArnaudMoncondhuy\Synapse\MemoryWords;

/**
 * Des morceaux de mémoire gardés en mémoire, pour les tests d'une application, sans PostgreSQL :
 * le même classement par places fusionnées que la table du paquet, et la même distance de sens
 * (cosinus). Les mots s'y comparent sans accents ni majuscules, un « s » ou un « x » final
 * mis à part ; la base, elle, les réduit selon sa langue.
 */
final class InMemoryMemoryChunks implements MemoryChunks
{
    /** @var array<string, array<string, array{id: string, chunk: MemoryChunk, vector: ?list<float>, model: ?string}>> */
    private array $rows = [];

    private int $next = 0;

    public function digests(string $account): array
    {
        return array_map(static fn (array $row): string => $row['chunk']->digest(), $this->rows[$account] ?? []);
    }

    public function keep(string $account, MemoryChunk $chunk): void
    {
        $this->rows[$account][$chunk->key()] = ['id' => \sprintf('chunk-%d', ++$this->next), 'chunk' => $chunk, 'vector' => null, 'model' => null];
    }

    public function forget(string $account, array $keys): int
    {
        $gone = 0;

        foreach ($keys as $key) {
            if (isset($this->rows[$account][$key])) {
                unset($this->rows[$account][$key]);
                ++$gone;
            }
        }

        return $gone;
    }

    public function awaitingSense(string $account, int $limit): array
    {
        $waiting = array_values(array_filter($this->rows[$account] ?? [], static fn (array $row): bool => $row['chunk']->bySense && null === $row['vector']));
        usort($waiting, static fn (array $a, array $b): int => $b['chunk']->at <=> $a['chunk']->at);

        return array_map(static fn (array $row): array => ['id' => $row['id'], 'title' => $row['chunk']->title, 'text' => $row['chunk']->text], \array_slice($waiting, 0, max(1, $limit)));
    }

    public function sense(string $id, array $vector, string $model): void
    {
        foreach ($this->rows as $account => $rows) {
            foreach ($rows as $key => $row) {
                if ($id === $row['id']) {
                    $this->rows[$account][$key] = ['id' => $row['id'], 'chunk' => $row['chunk'], 'vector' => $vector, 'model' => $model];
                }
            }
        }
    }

    /** Le modèle qui a rendu l'empreinte d'un morceau, ou nul. */
    public function modelOf(string $account, string $key): ?string
    {
        return $this->rows[$account][$key]['model'] ?? null;
    }

    public function search(string $account, ChunkQuery $query): array
    {
        $rows = array_filter($this->rows[$account] ?? [], static fn (array $row): bool => (null === $query->sources || \in_array($row['chunk']->source, $query->sources, true))
            && (null === $query->since || $row['chunk']->at >= $query->since));
        $ranked = [];

        if ([] !== $query->words) {
            $scored = [];

            foreach ($rows as $key => $row) {
                $score = self::wordScore($row['chunk'], $query->words, $query->typed);

                if ($score > 0) {
                    $scored[$key] = $score;
                }
            }

            uksort($scored, static fn (string $a, string $b): int => [$scored[$b], $rows[$b]['chunk']->at] <=> [$scored[$a], $rows[$a]['chunk']->at]);
            $ranked[] = array_map(static fn (): ?float => null, \array_slice($scored, 0, self::RANKED, true));
        }

        if (null !== $query->vector) {
            $dimensions = max(16, min(\count($query->vector), $query->dimensions));
            $vector = \array_slice($query->vector, 0, $dimensions);
            $near = [];

            foreach ($rows as $key => $row) {
                if (null !== $row['vector']) {
                    $near[$key] = self::distance($vector, \array_slice($row['vector'], 0, $dimensions));
                }
            }

            asort($near);
            $ranked[] = \array_slice($near, 0, self::RANKED, true);
        }

        $fused = [];

        foreach ($ranked as $index => $list) {
            $place = 0;

            foreach ($list as $key => $near) {
                ++$place;
                $fused[$key] ??= ['score' => 0.0, 'near' => null, 'by_words' => false];
                $fused[$key]['score'] += 1.0 / (self::RANKED + $place);

                if (null !== $near) {
                    $fused[$key]['near'] = null === $fused[$key]['near'] ? $near : min($near, $fused[$key]['near']);
                }

                $fused[$key]['by_words'] = $fused[$key]['by_words'] || ([] !== $query->words && 0 === $index);
            }
        }

        uksort($fused, static fn (string $a, string $b): int => [$fused[$b]['score'], $rows[$b]['chunk']->at] <=> [$fused[$a]['score'], $rows[$a]['chunk']->at]);
        $hits = [];

        foreach (\array_slice($fused, 0, max(1, $query->limit), true) as $key => $found) {
            $chunk = $rows[$key]['chunk'];
            $hits[] = new MemoryHit($chunk->source, $chunk->sourceId, $chunk->part, $chunk->at, mb_substr($chunk->title, 0, MemoryChunk::MAX_TITLE), $chunk->text, $found['score'], $found['near'], $found['by_words']);
        }

        return $hits;
    }

    public function counts(string $account): array
    {
        $rows = $this->rows[$account] ?? [];

        return [
            'chunks' => \count($rows),
            'sensed' => \count(array_filter($rows, static fn (array $row): bool => null !== $row['vector'])),
            'awaiting' => \count(array_filter($rows, static fn (array $row): bool => $row['chunk']->bySense && null === $row['vector'])),
        ];
    }

    /**
     * Combien les mots de la recherche répondent : deux par mot trouvé dans le titre, un dans le
     * texte ; pendant la frappe, tous les mots doivent répondre, le dernier comme un début de mot.
     *
     * @param list<string> $words
     */
    private static function wordScore(MemoryChunk $chunk, array $words, bool $typed): int
    {
        $title = self::tokens($chunk->title);
        $text = self::tokens($chunk->text);
        $score = 0;
        $last = \count($words) - 1;

        foreach ($words as $index => $word) {
            $prefix = $typed && $index === $last;
            $found = self::has($title, $word, $prefix) ? 2 : (self::has($text, $word, $prefix) ? 1 : 0);

            if ($typed && 0 === $found) {
                return 0;
            }

            $score += $found;
        }

        return $score;
    }

    /**
     * @param array<string, true> $tokens
     */
    private static function has(array $tokens, string $word, bool $prefix): bool
    {
        $word = self::stem(MemoryWords::fold($word));

        if (!$prefix) {
            return isset($tokens[$word]);
        }

        foreach (array_keys($tokens) as $token) {
            if (str_starts_with((string) $token, $word)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, true>
     */
    private static function tokens(string $text): array
    {
        $tokens = [];

        foreach (preg_split('/[^\p{L}\p{N}]+/u', $text, -1, \PREG_SPLIT_NO_EMPTY) ?: [] as $token) {
            $tokens[self::stem(MemoryWords::fold($token))] = true;
        }

        return $tokens;
    }

    private static function stem(string $word): string
    {
        return mb_strlen($word) > 3 && \in_array(mb_substr($word, -1), ['s', 'x'], true) ? mb_substr($word, 0, -1) : $word;
    }

    /**
     * La distance cosinus de deux empreintes, de 0 (même sens) à 2.
     *
     * @param list<float> $a
     * @param list<float> $b
     */
    private static function distance(array $a, array $b): float
    {
        $dot = 0.0;
        $na = 0.0;
        $nb = 0.0;

        foreach ($a as $index => $x) {
            $y = $b[$index] ?? 0.0;
            $dot += $x * $y;
            $na += $x * $x;
            $nb += $y * $y;
        }

        return 0.0 === $na || 0.0 === $nb ? 1.0 : 1.0 - $dot / (sqrt($na) * sqrt($nb));
    }
}
