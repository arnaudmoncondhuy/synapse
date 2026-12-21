<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Une adresse d'où un agent a appelé le serveur MCP : quand pour la première et la dernière fois,
 * et pour quel compte la dernière fois.
 */
final readonly class McpAgentAddress
{
    /**
     * @param string $agent   l'agent, sous le nom que lui donne l'application ({@see McpCallAgent})
     * @param string $address son adresse IP
     */
    public function __construct(
        public string $agent,
        public string $address,
        public ?string $account,
        public \DateTimeImmutable $firstSeenAt,
        public \DateTimeImmutable $lastSeenAt,
    ) {
        if ('' === $agent || \strlen($agent) > 190) {
            throw new \InvalidArgumentException('Le nom d\'un agent compte de 1 à 190 octets.');
        }

        if ('' === $address || \strlen($address) > 64) {
            throw new \InvalidArgumentException('Une adresse compte de 1 à 64 octets.');
        }
    }
}
