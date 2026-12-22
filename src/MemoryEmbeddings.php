<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Ce qui calcule les empreintes de sens de la mémoire : celles des morceaux à ranger, et celle d'une
 * recherche. Par défaut, la porte, sous l'usage des empreintes (`Memory\GatewayMemoryEmbeddings`) ;
 * une application peut fournir la sienne (`synapse.memory.embeddings`), et prendre
 * `Testing\ScriptedMemoryEmbeddings` dans ses tests.
 *
 * Les empreintes rendues ont la longueur que la mémoire range (`synapse.memory.dimensions`) :
 * une autre longueur, ou pas une empreinte par texte, compte comme une panne. Rien de secret n'est
 * jamais demandé ici : la mémoire écarte ce qui en porte avant l'appel.
 */
interface MemoryEmbeddings
{
    /**
     * Les empreintes des morceaux à ranger, une par texte, dans l'ordre reçu.
     *
     * @param non-empty-list<EmbeddingText> $texts
     *
     * @throws CeilingReached quand un plafond empêche le calcul : les morceaux attendent le passage suivant
     * @throws \Throwable     sur toute autre panne, qui les fait attendre aussi
     */
    public function documents(string $account, array $texts): EmbeddingResult;

    /**
     * L'empreinte d'une recherche, seule dans le résultat.
     *
     * @throws CeilingReached quand un plafond empêche le calcul : la recherche se fait par les mots seuls
     * @throws \Throwable     sur toute autre panne, qui la laisse aussi aux mots seuls
     */
    public function query(string $account, string $text): EmbeddingResult;
}
