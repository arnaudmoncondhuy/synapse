<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Le relevé des appels MCP : ceux que reçoit le serveur de l'application, et ceux que l'assistant
 * fait aux serveurs distants.
 */
interface McpCalls
{
    public function add(McpCall $call): void;

    /**
     * Les appels, du plus récent au plus ancien.
     *
     * @return list<McpCall>
     */
    public function latest(int $limit = 50): array;

    /**
     * Combien d'appels cette personne a fait faire au serveur de l'application depuis ce moment,
     * refus et appels aux serveurs distants non comptés.
     */
    public function countSince(string $account, \DateTimeImmutable $since): int;
}
