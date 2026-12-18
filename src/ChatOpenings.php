<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Ce qu'une application montre dans une discussion qui n'a pas commencé : ce que l'assistant peut
 * faire à cet endroit, et des pistes pour commencer. Facultatif : sans ce service, une discussion
 * vide ne montre que sa phrase d'accueil.
 */
interface ChatOpenings
{
    /**
     * Les pistes de ce sujet — nul, la page sans fiche —, trois ou quatre au plus pour rester un
     * choix d'un coup d'œil.
     *
     * @return list<ChatOpening>
     */
    public function openings(?string $subject): array;

    /**
     * Ce que l'assistant peut faire sur ce sujet, une ligne chacun, dit à la personne : « Lire et
     * résumer la fiche du dossier ». Vide, la discussion n'en dit rien.
     *
     * @return list<string>
     */
    public function abilities(?string $subject): array;
}
