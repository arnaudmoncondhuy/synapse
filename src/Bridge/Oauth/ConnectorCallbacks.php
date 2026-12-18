<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Oauth;

/**
 * Les seules adresses de retour qu'un client du serveur MCP peut inscrire, et vers lesquelles un
 * code d'autorisation peut partir. Elles se comparent au caractère près : ni préfixe, ni motif.
 */
final readonly class ConnectorCallbacks
{
    /**
     * @param list<non-empty-string> $allowed
     */
    public function __construct(public array $allowed)
    {
    }

    public function allows(string $uri): bool
    {
        return \in_array($uri, $this->allowed, true);
    }

    /**
     * Toutes les adresses demandées sont admises, et il y en a au moins une.
     *
     * @param array<mixed> $uris
     */
    public function allowsAll(array $uris): bool
    {
        return [] !== $uris && array_all($uris, fn (mixed $uri): bool => \is_string($uri) && $this->allows($uri));
    }
}
