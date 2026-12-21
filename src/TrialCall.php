<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Un appel de l'application à l'IA qui rend un format fixe — lire une note, trier un courriel —,
 * offert au banc d'essai (synapse:bench, clé `appel`) pour être joué contre ses cas.
 *
 * L'appel passe le contexte reçu à la porte, tel quel : c'est lui qui porte le modèle à essayer,
 * la répétition et le passage du banc dont le coût se lit au journal.
 */
interface TrialCall
{
    /**
     * Le nom sous lequel les cas du banc le citent.
     */
    public function name(): string;

    /**
     * @param array<string, mixed> $input ce que le cas donne (clé `entree`)
     *
     * @return array<string, mixed>|null les champs rendus, ou nul quand l'appel ne rend rien
     */
    public function call(array $input, CallContext $context): ?array;
}
