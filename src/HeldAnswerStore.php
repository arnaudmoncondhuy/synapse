<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Où se gardent les réponses arrêtées sur des gestes, d'une requête à l'autre.
 */
interface HeldAnswerStore
{
    /**
     * Garde la réponse ; une réponse déjà gardée sous la même clé est remplacée.
     */
    public function hold(HeldAnswer $held): void;

    /**
     * La réponse gardée sous cette clé, expirée ou non ; nul sans elle.
     */
    public function find(string $key): ?HeldAnswer;

    /**
     * Prend la réponse gardée sous cette clé : elle n'est plus gardée ensuite. Seul le premier
     * appel la rend ; un autre, en même temps ou après, rend nul. Une réponse expirée, ou faite pour
     * un autre compte, ne se prend pas et rend nul ; celle d'un autre compte reste gardée.
     */
    public function take(string $key, ?string $account, \DateTimeImmutable $now): ?HeldAnswer;

    /**
     * N'en garde plus rien ; sans réponse sous cette clé, ne fait rien.
     */
    public function drop(string $key): void;

    /**
     * Oublie les réponses expirées à cet instant.
     */
    public function dropExpired(\DateTimeImmutable $now): void;
}
