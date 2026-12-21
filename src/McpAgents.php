<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Là où se gardent les passages des agents qui appellent le serveur MCP : une ligne par agent et
 * par adresse.
 */
interface McpAgents
{
    /**
     * Note un passage : la première fois pour cette adresse, ou une fois de plus.
     */
    public function see(string $agent, string $address, ?string $account, \DateTimeImmutable $at): void;

    /**
     * @return list<McpAgentAddress> les adresses de cet agent vues depuis ce moment, de la plus récente à la plus ancienne
     */
    public function addresses(string $agent, \DateTimeImmutable $since): array;

    /**
     * @return list<McpAgentAddress> le dernier passage de chaque agent, du plus récent au plus ancien
     */
    public function latest(): array;

    /**
     * Oublie les adresses qu'aucun passage n'a revues depuis ce moment.
     *
     * @return int combien
     */
    public function forget(\DateTimeImmutable $before): int;
}
