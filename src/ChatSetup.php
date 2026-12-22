<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Ce que l'application dit à la fenêtre de discussion : qui parle, de quoi il peut parler, et
 * comment l'assistant répond à cet endroit.
 *
 * Le sujet est un texte que l'application choisit et pose sur la page — « projet:42 », « espace »
 * —, et que les fils gardent : un fil ouvert sur un sujet ne se montre que là. Sans sujet, la
 * liste montre les fils qui ne portent sur aucun. L'API du téléphone les donne tous à la fois avec
 * `all=1`, chacun avec son sujet, sauf ceux dont {@see allows()} refuse le sujet.
 *
 * L'application nomme son service dans la clé `synapse.chat.setup`. Sans elle, les pages de
 * discussion ne répondent pas.
 */
interface ChatSetup
{
    /**
     * Le compte de la personne qui parle, ou nul quand l'application n'a pas de comptes.
     */
    public function account(): ?string;

    /**
     * Si la personne peut parler de ce sujet. Un refus rend la page introuvable.
     */
    public function allows(?string $subject): bool;

    /**
     * L'usage des réponses données sur ce sujet.
     */
    public function purpose(?string $subject): Purpose;

    /**
     * La consigne de l'application pour la réponse qui part dans ce fil.
     */
    public function instructions(Conversation $conversation): string;

    /**
     * @return list<Capability> ce que le fournisseur peut faire lui-même dans ce fil
     */
    public function capabilities(Conversation $conversation): array;

    /**
     * Une application qui place ses outils rend ici {@see ToolPlaces::in()} de l'endroit du fil.
     *
     * @return list<string>|null les noms des outils permis dans ce fil, ou nul pour tous ceux que la personne a le droit d'utiliser
     */
    public function tools(Conversation $conversation): ?array;
}
