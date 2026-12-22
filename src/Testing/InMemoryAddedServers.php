<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Testing;

use ArnaudMoncondhuy\Synapse\AddedServer;
use ArnaudMoncondhuy\Synapse\AddedServers;

/**
 * Les serveurs MCP ajoutés par les personnes, en mémoire, pour les tests d'une application.
 */
final class InMemoryAddedServers implements AddedServers
{
    /** @var array<string, AddedServer> */
    private array $servers = [];

    public function of(string $account): array
    {
        return array_values(array_filter($this->servers, static fn (AddedServer $server): bool => $server->account === $account));
    }

    public function find(string $account, string $id): ?AddedServer
    {
        $server = $this->servers[$id] ?? null;

        return $server?->account === $account ? $server : null;
    }

    public function add(AddedServer $server): void
    {
        $this->servers[$server->id] = $server;
    }

    public function update(AddedServer $server): void
    {
        if (null !== $this->find($server->account, $server->id)) {
            $this->servers[$server->id] = $server;
        }
    }

    public function remove(string $account, string $id): bool
    {
        if (null === $this->find($account, $id)) {
            return false;
        }

        unset($this->servers[$id]);

        return true;
    }

    public function locked(string $account, string $id, \Closure $work): mixed
    {
        return $work();
    }
}
