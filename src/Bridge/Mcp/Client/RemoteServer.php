<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Mcp\Client;

/**
 * Un serveur MCP distant, tel que l'application le déclare sous `synapse.mcp_clients`, ou tel qu'une
 * personne l'a ajouté pour elle.
 *
 * @internal
 */
final readonly class RemoteServer
{
    /**
     * @param string      $name       le nom que l'application lui donne
     * @param string      $url        son adresse, en HTTP « streamable »
     * @param string      $title      son nom lisible, que le modèle et la personne lisent
     * @param string      $prefix     ce qui précède le nom de chacun de ses outils, pour le modèle
     * @param bool        $contacts   vrai quand le modèle a besoin des courriels et des téléphones de ses réponses
     * @param float       $timeout    le plus long qu'un échange attend, en secondes
     * @param int         $listFor    combien de secondes sa liste d'outils se garde
     * @param string|null $connection sa connexion, pour un serveur ajouté par une personne ({@see \ArnaudMoncondhuy\Synapse\AddedServer}) : sa session et sa liste d'outils n'en servent pas une autre
     * @param int|null    $most       la plus grande réponse lue, en octets ; nul quand le client HTTP la borne lui-même
     */
    public function __construct(
        public string $name,
        public string $url,
        public string $title,
        public string $prefix,
        public bool $contacts = false,
        public float $timeout = 10.0,
        public int $listFor = 300,
        public ?string $connection = null,
        public ?int $most = null,
    ) {
    }

    /**
     * Si une personne l'a ajouté : ce qu'il dit de lui et de ses outils n'est alors l'œuvre de
     * personne que l'application connaisse.
     */
    public function added(): bool
    {
        return null !== $this->connection;
    }

    /**
     * Ce qui sépare ses sessions et ses listes d'outils de celles d'un autre serveur ou compte.
     */
    public function key(?string $account): string
    {
        return $this->name.'|'.($account ?? '').(null === $this->connection ? '' : '|'.$this->connection);
    }
}
