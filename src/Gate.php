<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Le juge des droits : il pose l'identité d'un acteur, et dit ce qu'elle a le droit d'appeler.
 *
 * Le moteur n'accorde rien lui-même. Sans juge, il refuse de démarrer.
 */
interface Gate
{
    /**
     * Exécute un traitement sous l'identité d'un acteur, puis rend la main à l'identité d'avant.
     *
     * @template T
     *
     * @param \Closure(): T $work
     *
     * @return T
     *
     * @throws UnknownActor quand l'application ne connaît pas ce compte
     */
    public function during(Actor $actor, \Closure $work): mixed;

    /**
     * L'acteur dont l'identité est en place, s'il y en a une.
     */
    public function actor(): ?Actor;

    /**
     * Pourquoi l'identité en place n'a pas le droit d'appeler cet outil. Rien, si elle l'a.
     */
    public function refusalOf(string $tool): ?string;

    /**
     * Ce qu'il faut dire d'une erreur levée par un outil quand c'est un refus de droit. Rien,
     * si l'erreur est d'une autre nature.
     */
    public function refusalIn(\Throwable $failure): ?string;
}
