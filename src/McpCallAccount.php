<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Le compte pour lequel le serveur MCP de l'application travaille, quand ce n'est pas l'identifiant
 * de la personne du jeton : un connecteur qui agit pour une personne sous un autre nom, une clé
 * qui lit les données d'un compte.
 *
 * Ce compte est celui que les outils reçoivent du contexte (`FromContext::ACCOUNT`), que le relevé
 * des appels garde et que la limite d'appels par minute compte. Une application en déclare un
 * service sous le nom de cette interface ; sans lui, c'est la personne du jeton.
 */
interface McpCallAccount
{
    /**
     * Le compte de la requête MCP en cours ; nul quand elle n'en a pas.
     */
    public function account(): ?string;
}
