<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Les noms qui désignent la personne d'un appel, à ne jamais laisser partir vers un moteur de
 * recherche : son prénom, ses proches, son travail, sa ville. L'application les connaît, le paquet
 * non.
 *
 * Une application qui en déclare un service sous le nom de cette interface le voit lu par la porte
 * avant chaque appel qui peut chercher sur internet ({@see PublicText}).
 */
interface PrivateNames
{
    /**
     * @return list<string>
     */
    public function of(CallContext $context): array;
}
