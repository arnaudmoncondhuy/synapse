<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Mcp\Client;

/**
 * Un serveur MCP distant tel que l'application le déclare sous `synapse.mcp_clients`.
 *
 * @internal
 */
final readonly class RemoteServer
{
    /**
     * @param string $name     le nom que l'application lui donne
     * @param string $url      son adresse, en HTTP « streamable »
     * @param string $title    son nom lisible, que le modèle et la personne lisent
     * @param string $prefix   ce qui précède le nom de chacun de ses outils, pour le modèle
     * @param bool   $contacts vrai quand le modèle a besoin des courriels et des téléphones de ses réponses
     * @param float  $timeout  le plus long qu'un échange attend, en secondes
     * @param int    $listFor  combien de secondes sa liste d'outils se garde
     */
    public function __construct(
        public string $name,
        public string $url,
        public string $title,
        public string $prefix,
        public bool $contacts = false,
        public float $timeout = 10.0,
        public int $listFor = 300,
    ) {
    }
}
