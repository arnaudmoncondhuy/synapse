<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Le recalcul unique après une rafale : dix changements de suite ne demandent qu'un travail, fait
 * par la dernière demande, quand plus rien n'arrive. Chaque demande reçoit un ticket ; au moment
 * de faire le travail, seul le ticket de la dernière passe, et la rafale se ferme. Une rafale qui
 * dure trop laisse passer une demande en cours de route, pour que le travail ne recule pas sans
 * fin. Partagé entre les processus.
 */
interface Bursts
{
    /**
     * Compte une demande de plus dans la rafale de cette clé.
     *
     * @return string le ticket de la demande
     */
    public function note(string $key, \DateTimeImmutable $at): string;

    /**
     * Vrai pour la demande qui doit faire le travail maintenant : la dernière de la rafale, qui se
     * ferme alors ; ou, quand la rafale dure depuis `$longest` secondes, la première qui arrive,
     * et la rafale repart de zéro. Faux pour les autres, qui n'ont rien à faire.
     *
     * @param int|null $longest le plus de secondes qu'une rafale fait attendre le travail ; nul, sans fin
     */
    public function pass(string $key, string $ticket, \DateTimeImmutable $now, ?int $longest = null): bool;

    public function get(string $key): ?Burst;
}
