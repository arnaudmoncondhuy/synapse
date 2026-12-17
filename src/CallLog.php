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
}
