<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Le nom de l'agent qui fait la requête MCP en cours, dans les mots de l'application : « agent »
 * pour un robot qui a sa clé, « connecteur » pour celui de claude.ai. Par défaut, le client OAuth
 * du jeton, ou la personne du jeton.
 */
interface McpCallAgent
{
    /**
     * Nul quand la requête n'a pas d'agent à suivre.
     */
    public function agent(): ?string;
}
