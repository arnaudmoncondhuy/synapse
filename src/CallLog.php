<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Le journal des appels au modèle.
 *
 * Le paquet en livre un en base, par Doctrine ; une application le remplace en déclarant son
 * propre service sous ce nom.
 */
interface CallLog
{
    public function record(CallRecord $record): void;

    /**
     * Ce qui a été dépensé depuis ce moment, dans la monnaie de référence : pour tous les usages,
     * ou pour celui-là seulement.
     */
    public function spentSince(\DateTimeImmutable $since, Currency $reference, ?Purpose $purpose = null): Money;

    /**
     * Ce qu'a déjà coûté une réponse, tous ses appels ensemble, dans la monnaie de référence.
     */
    public function spentInRun(string $run, Currency $reference): Money;

    /**
     * Les appels depuis ce moment, regroupés jour par jour.
     *
     * @return list<CallTally>
     */
    public function tally(\DateTimeImmutable $since): array;

    /**
     * Les appels que la recherche retient, du plus récent au plus ancien.
     *
     * @return list<CallRecord>
     */
    public function search(CallQuery $query, int $limit = 50, int $offset = 0): array;

    /**
     * Combien d'appels la recherche retient.
     */
    public function count(CallQuery $query): int;

    /**
     * Les appels que la recherche retient, additionnés par jour, par modèle, par usage….
     *
     * @return list<CallGroup> la plus grosse dépense d'abord
     */
    public function breakdown(CallQuery $query, CallGrouping $by): array;

    /**
     * Un appel, par son identifiant, ou nul s'il n'est pas au journal.
     */
    public function get(string $id): ?CallRecord;
}
