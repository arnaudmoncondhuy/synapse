<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Ce qui annonce des choses prévues pour une personne : ses rappels, ses veilles, les réveils de
 * l'assistant. L'application déclare un service par source ; l'interface suffit à le faire
 * connaître de {@see Schedule\Upcoming}, qui y joint les tâches posées et les mots gardés.
 */
interface PlannedSource
{
    /**
     * Son nom stable, unique parmi les sources ; ce qu'elle annonce le porte ({@see Planned::$source}).
     */
    public function name(): string;

    /**
     * Ce qui est prévu pour cette personne, et pour elle seule, dans n'importe quel ordre.
     *
     * @return iterable<Planned>
     */
    public function planned(string $account, \DateTimeImmutable $now): iterable;

    /**
     * Arrête une chose prévue de cette personne.
     *
     * @return bool faux quand elle ne peut pas l'arrêter, qu'elle n'est plus prévue ou qu'elle n'est pas à elle
     */
    public function stop(string $account, string $id, \DateTimeImmutable $now): bool;
}
