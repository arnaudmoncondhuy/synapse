<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Les notes de l'assistant.
 */
interface Memories
{
    public function add(Memory $memory): void;

    /**
     * Ce qu'une réponse relit : les notes de la personne et celles du sujet du fil, les plus
     * récentes d'abord.
     *
     * @return list<Memory>
     */
    public function recall(?string $account, ?string $subject, int $limit = Memory::RECALLED): array;

    /**
     * Ce que la personne voit sur sa page : ses notes, et celles qu'elle a retenues pour un sujet.
     *
     * @return list<Memory>
     */
    public function of(string $account): array;

    /**
     * Efface une note de la personne, ou une note de sujet qu'elle a retenue.
     *
     * @return bool vrai quand une note s'est effacée
     */
    public function forget(string $id, string $account): bool;
}
