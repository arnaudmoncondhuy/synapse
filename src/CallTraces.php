<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Là où se rangent les traces des appels.
 *
 * Le paquet en livre un en base, par Doctrine ; une application le remplace en déclarant son
 * propre service sous ce nom.
 */
interface CallTraces
{
    public function record(CallTrace $trace): void;

    /**
     * La trace d'un appel, par l'identifiant de sa ligne au journal, ou nulle s'il n'en a pas.
     */
    public function get(string $callId): ?CallTrace;

    /**
     * Efface les traces écrites avant ce moment.
     *
     * @return int combien ont été effacées
     */
    public function purge(\DateTimeImmutable $before): int;
}
