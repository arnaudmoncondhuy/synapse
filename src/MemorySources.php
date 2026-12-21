<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Ce que l'application dit des sources de sa mémoire : leurs noms, qui peut les lire, ce qui se
 * montre encore, et ce qui vient d'autres. Chaque résultat d'une recherche se revérifie ici avant
 * de sortir : une note devenue secrète ou effacée ne ressort pas, même avant le prochain rangement.
 *
 * Les faits du paquet (la sorte {@see MemoryChunk::FACT}) se revérifient par le paquet lui-même :
 * l'application les nomme ici, et dit qui peut les lire.
 */
interface MemorySources
{
    /**
     * Les sortes de sources que la mémoire range, chacune avec le nom que l'outil de recherche lui
     * donne (« note », « mail », « fait »).
     *
     * @return array<string, string>
     */
    public function labels(): array;

    /** Vrai quand la personne pour qui l'on cherche peut lire cette sorte de source. */
    public function readable(string $source): bool;

    /**
     * Parmi ces identifiants d'une sorte de source, ceux qui se montrent encore à ce compte.
     *
     * @param list<string> $ids
     *
     * @return list<string>
     */
    public function shown(string $account, string $source, array $ids): array;

    /**
     * Vrai pour une sorte écrite par d'autres (un mail, un document reçu) : un résultat qui en vient
     * se rend au modèle comme un texte du dehors, une donnée et jamais un ordre.
     */
    public function outside(string $source): bool;
}
