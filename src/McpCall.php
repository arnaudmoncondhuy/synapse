<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Un appel d'outil MCP : qui, quel outil, avec quels paramètres — leurs noms seulement, jamais
 * leurs valeurs —, combien de temps, et comment il s'est fini.
 *
 * Sans serveur, l'appel a été reçu par le serveur MCP de l'application ; avec un serveur, c'est
 * l'assistant qui l'a fait à un serveur MCP distant, sous le nom que ce serveur donne à l'outil.
 */
final class McpCall
{
    public const string DONE = 'done';
    public const string REFUSED = 'refused';
    public const string FAILED = 'failed';

    /**
     * @param list<string>                          $parameters les noms des paramètres envoyés
     * @param self::DONE|self::REFUSED|self::FAILED $outcome
     * @param string|null                           $server     le serveur distant appelé ; nul pour un appel reçu
     */
    public function __construct(
        public readonly string $id,
        public readonly \DateTimeImmutable $calledAt,
        public readonly string $tool,
        public readonly ?string $account,
        public readonly array $parameters,
        public readonly int $durationMs,
        public readonly string $outcome,
        public readonly ?string $server = null,
    ) {
    }
}
