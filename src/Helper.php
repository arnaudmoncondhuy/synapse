<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Un aide : un assistant spécialisé auquel l'assistant principal confie une sous-tâche, par
 * l'outil commun « delegate ». Il répond sous son propre usage — son modèle, ses allers-retours,
 * son plafond par réponse —, avec sa consigne et ses seuls outils, au nom de la même personne.
 */
interface Helper
{
    /**
     * Le nom sous lequel l'assistant principal l'appelle : des minuscules, des chiffres et des
     * tirets bas, de 1 à 40.
     */
    public function name(): string;

    /**
     * Ce qu'il sait faire, en une phrase, pour que l'assistant principal sache quoi lui confier.
     */
    public function description(): string;

    public function purpose(): Purpose;

    public function instructions(): string;

    /**
     * Les noms des outils qu'il peut utiliser ; aucun s'il n'en a pas besoin. Il ne confie jamais
     * rien à un autre aide.
     *
     * @return list<string>
     */
    public function tools(): array;
}
