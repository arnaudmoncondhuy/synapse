<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Agent;

/**
 * Un outil qui change quelque chose : il ne s'exécute qu'après l'accord de la personne.
 *
 * Quand le modèle le demande, la réponse s'arrête sur la description du geste ; la personne
 * accepte ou refuse, et la réponse reprend avec ce qu'elle a décidé.
 */
interface Gesture
{
    /**
     * Ce que le geste fera, en une phrase que la personne lit avant d'accepter.
     *
     * @param array<string, mixed> $arguments ce que le modèle a demandé
     */
    public static function describe(array $arguments): string;
}
