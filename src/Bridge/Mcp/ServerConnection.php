<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Mcp;

use ArnaudMoncondhuy\Synapse\AddedServer;
use ArnaudMoncondhuy\Synapse\AddedServerState;
use ArnaudMoncondhuy\Synapse\Bridge\Mcp\Client\AddressGuard;

/**
 * Un serveur MCP ajouté, tel que la personne le voit : rien de ce qui l'ouvre n'y est.
 */
final readonly class ServerConnection
{
    /**
     * @param string                  $address     l'origine de son adresse, « https://hôte », sans la suite
     * @param string                  $name        son nom dans les accords et le relevé des appels ; le nom de ses outils commence par lui
     * @param \DateTimeImmutable|null $connectedAt la dernière connexion faite
     */
    public function __construct(
        public string $id,
        public string $title,
        public string $address,
        public string $name,
        public AddedServerState $state,
        public \DateTimeImmutable $createdAt,
        public ?\DateTimeImmutable $connectedAt,
    ) {
    }

    public static function of(AddedServer $server): self
    {
        return new self($server->id, $server->title, AddressGuard::shown($server->address), $server->name(), $server->state, $server->createdAt, $server->connectedAt);
    }
}
