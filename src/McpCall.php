<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Un appel d'outil reçu par le serveur MCP : qui, quel outil, avec quels paramètres — leurs noms
 * seulement, jamais leurs valeurs —, combien de temps, et comment il s'est fini.
 */
final class McpCall
{
    public const string DONE = 'done';
    public const string REFUSED = 'refused';
    public const string FAILED = 'failed';

    /**
     * @param list<string>                          $parameters les noms des paramètres envoyés
     * @param self::DONE|self::REFUSED|self::FAILED $outcome
     */
    public function __construct(
        public readonly string $id,
        public readonly \DateTimeImmutable $calledAt,
        public readonly string $tool,
        public readonly ?string $account,
        public readonly array $parameters,
        public readonly int $durationMs,
        public readonly string $outcome,
    ) {
    }
}
