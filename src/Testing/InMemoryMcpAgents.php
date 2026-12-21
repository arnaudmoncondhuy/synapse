<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Testing;

use ArnaudMoncondhuy\Synapse\McpAgentAddress;
use ArnaudMoncondhuy\Synapse\McpAgents;

/**
 * Les passages des agents MCP en mémoire, pour les tests d'une application.
 */
final class InMemoryMcpAgents implements McpAgents
{
    /** @var array<string, McpAgentAddress> par agent et adresse */
    private array $seen = [];

    public function see(string $agent, string $address, ?string $account, \DateTimeImmutable $at): void
    {
        $key = $agent."\n".$address;
        $this->seen[$key] = new McpAgentAddress($agent, $address, $account, $this->seen[$key]->firstSeenAt ?? $at, $at);
    }

    public function addresses(string $agent, \DateTimeImmutable $since): array
    {
        return self::sorted(array_filter($this->seen, static fn (McpAgentAddress $seen): bool => $seen->agent === $agent && $seen->lastSeenAt >= $since));
    }

    public function latest(): array
    {
        $latest = [];

        foreach (self::sorted($this->seen) as $seen) {
            $latest[$seen->agent] ??= $seen;
        }

        return array_values($latest);
    }

    public function forget(\DateTimeImmutable $before): int
    {
        $kept = array_filter($this->seen, static fn (McpAgentAddress $seen): bool => $seen->lastSeenAt >= $before);
        $forgotten = \count($this->seen) - \count($kept);
        $this->seen = $kept;

        return $forgotten;
    }

    /**
     * @param array<string, McpAgentAddress> $seen
     *
     * @return list<McpAgentAddress>
     */
    private static function sorted(array $seen): array
    {
        $seen = array_values($seen);
        usort($seen, static fn (McpAgentAddress $a, McpAgentAddress $b): int => [$b->lastSeenAt, $a->address] <=> [$a->lastSeenAt, $b->address]);

        return $seen;
    }
}
