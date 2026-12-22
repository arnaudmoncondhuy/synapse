<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Où se rangent les serveurs MCP que les personnes ajoutent. Tout s'y demande pour un compte : ce
 * qui est à un autre n'existe pas.
 */
interface AddedServers
{
    /**
     * Ceux de ce compte, du plus ancien au plus récent.
     *
     * @return list<AddedServer>
     */
    public function of(string $account): array;

    public function find(string $account, string $id): ?AddedServer;

    public function add(AddedServer $server): void;

    /**
     * Range ce qui a changé d'un serveur : son état, son scellé, sa connexion. Un serveur retiré
     * entre-temps ne revient pas.
     */
    public function update(AddedServer $server): void;

    /**
     * @return bool faux quand ce compte n'a pas ce serveur
     */
    public function remove(string $account, string $id): bool;

    /**
     * Fait ce travail en étant seul sur ce serveur : deux renouvellements de jeton en même temps
     * feraient perdre la connexion. Le travail relit le serveur avant d'agir.
     *
     * @template T
     *
     * @param \Closure(): T $work
     *
     * @return T
     */
    public function locked(string $account, string $id, \Closure $work): mixed;
}
