<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Mcp;

use ArnaudMoncondhuy\Synapse\McpAgentAddress;
use ArnaudMoncondhuy\Synapse\McpAgentAlerts;
use ArnaudMoncondhuy\Synapse\McpAgents;
use ArnaudMoncondhuy\Synapse\McpCallAgent;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Suit les agents qui appellent le serveur MCP : à chaque appel d'outil, le dernier passage de
 * l'agent et l'adresse d'où il appelle. Un agent connu qui appelle d'une adresse qu'il n'a pas eue
 * depuis `$days` jours alerte l'application ({@see McpAgentAlerts}) : sa clé est peut-être entre
 * d'autres mains. Le premier passage d'un agent n'alerte pas. Un suivi qui échoue ne casse jamais
 * l'appel.
 */
final readonly class AgentWatch
{
    public const int DAYS = 90;

    public function __construct(
        private McpAgents $agents,
        private RequestStack $requests,
        private ClockInterface $clock,
        private ?McpCallAgent $agent = null,
        private ?McpAgentAlerts $alerts = null,
        private int $days = self::DAYS,
        private ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * @param string|null $account le compte de l'appel
     */
    public function seen(?string $account): void
    {
        try {
            $agent = $this->agent?->agent();
            $address = $this->requests->getMainRequest()?->getClientIp();

            if (null === $agent || '' === $agent || null === $address || '' === $address) {
                return;
            }

            $now = $this->clock->now();
            $since = $now->modify(\sprintf('-%d days', $this->days));
            $known = $this->agents->addresses($agent, $since);
            $addresses = array_map(static fn (McpAgentAddress $seen): string => $seen->address, $known);
            $this->agents->see($agent, $address, $account, $now);

            if (\in_array($address, $addresses, true)) {
                return;
            }

            $this->agents->forget($since);

            if ([] === $known) {
                return;
            }

            $this->logger?->warning('L\'agent MCP « {agent} » appelle d\'une adresse nouvelle.', ['agent' => $agent]);
            $this->alerts?->newAddress(new McpAgentAddress($agent, $address, $account, $now, $now), $known);
        } catch (\Throwable $failure) {
            $this->logger?->error('Le passage d\'un agent MCP n\'a pas pu se noter.', ['exception' => $failure]);
        }
    }
}
