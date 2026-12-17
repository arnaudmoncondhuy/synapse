<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Les moments où la personne de la requête en cours est déjà prise, d'après l'agenda de
 * l'application. Le paquet en tire ses créneaux libres ; il ne lit aucun agenda lui-même.
 */
interface BusyTimes
{
    /**
     * Les moments occupés qui touchent cette période, dans n'importe quel ordre.
     *
     * @return list<array{\DateTimeImmutable, \DateTimeImmutable}> début et fin de chaque moment
     */
    public function between(\DateTimeImmutable $from, \DateTimeImmutable $to): array;
}
