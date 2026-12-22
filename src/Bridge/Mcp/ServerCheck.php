<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Mcp;

/**
 * Ce que donne l'essai d'un serveur ajouté.
 */
final readonly class ServerCheck
{
    /**
     * @param list<string> $tools   le nom de ses outils, tel que son serveur les nomme : un texte venu du dehors, à échapper
     * @param string|null  $problem pourquoi il ne sert pas, en une phrase pour la personne ; nul quand tout va
     * @param string|null  $reason  la sorte de problème, une constante de {@see \ArnaudMoncondhuy\Synapse\AddedServerRefused} : « denied » demande une clé ou une connexion
     */
    public function __construct(
        public ServerConnection $server,
        public array $tools = [],
        public ?string $problem = null,
        public ?string $reason = null,
    ) {
    }

    public function works(): bool
    {
        return null === $this->problem;
    }
}
