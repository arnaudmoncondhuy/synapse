<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Les morceaux de la mémoire d'un compte, et leurs empreintes de sens. Chaque lecture porte le
 * compte : ce qu'un compte garde, un autre ne le trouve jamais.
 */
interface MemoryChunks
{
    /** Combien de résultats chaque classement (mots, sens) propose avant la fusion. */
    public const int RANKED = 50;

    /**
     * L'empreinte de contenu de ce qui est rangé, par morceau (« source|identifiant|rang »).
     *
     * @return array<string, string>
     */
    public function digests(string $account): array;

    /** Range un morceau, ou le remplace s'il a changé : son empreinte de sens est alors à refaire. */
    public function keep(string $account, MemoryChunk $chunk): void;

    /**
     * Oublie ces morceaux : leur source n'existe plus, ou ne se confie plus.
     *
     * @param list<string> $keys « source|identifiant|rang »
     */
    public function forget(string $account, array $keys): int;

    /**
     * Les morceaux qui attendent leur empreinte de sens, les plus récents d'abord.
     *
     * @return list<array{id: string, title: string, text: string}>
     */
    public function awaitingSense(string $account, int $limit): array;

    /**
     * Range l'empreinte d'un morceau, avec le modèle qui l'a rendue.
     *
     * @param list<float> $vector
     */
    public function sense(string $id, array $vector, string $model): void;

    /**
     * Les morceaux qui répondent le mieux : un classement par les mots, un par le sens quand la
     * recherche a une empreinte, fusionnés par leurs places (1 / (50 + place) dans chaque liste),
     * les plus récents d'abord à égalité.
     *
     * @return list<MemoryHit>
     */
    public function search(string $account, ChunkQuery $query): array;

    /**
     * Combien de morceaux sont rangés, combien ont leur empreinte, combien l'attendent.
     *
     * @return array{chunks: int, sensed: int, awaiting: int}
     */
    public function counts(string $account): array;
}
