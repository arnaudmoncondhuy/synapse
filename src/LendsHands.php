<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Un réveil à deux étages qui prête des mains à sa réflexion ({@see WakeHand}).
 *
 * Facultatif : le réveil l'implémente en plus de {@see TwoStageWake}. Ce que les mains ont fait se
 * dit dans le mot du réveil : une réflexion qui agit sans rien dire le dit quand même, tant qu'un
 * mot est permis.
 */
interface LendsHands
{
    /**
     * Les mains prêtées maintenant à cette personne ; aucune quand l'application n'en permet pas.
     *
     * @return list<WakeHand>
     */
    public function hands(string $account, \DateTimeImmutable $now): array;

    /**
     * Le mot qui dit à la personne ce que les mains ont fait, quand la réflexion n'a rien dit.
     *
     * @param non-empty-list<string> $done les phrases des gestes faits
     */
    public function telling(string $account, array $done): string;
}
