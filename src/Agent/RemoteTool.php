<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Agent;

use ArnaudMoncondhuy\Synapse\Fence;
use Symfony\AI\Platform\Tool\Tool;

/**
 * Un outil servi par un serveur MCP distant : la classe que porte sa référence, et ce que ses
 * métadonnées disent de lui.
 *
 * Il est proposé et refusé comme les autres, par son nom et ses droits ; ce qu'il rend est un
 * texte venu du dehors, et un outil que son serveur n'annonce pas en lecture seule attend
 * l'accord de la personne.
 */
final class RemoteTool
{
    /** La métadonnée qui porte le nom du serveur. */
    public const string SERVER = 'synapse_mcp_server';

    /** La métadonnée qui porte le nom que le serveur donne à l'outil. */
    public const string NAME = 'synapse_mcp_tool';

    /** La métadonnée qui porte le nom lisible de l'outil, quand son serveur en donne un. */
    public const string TITLE = 'synapse_mcp_title';

    /** La métadonnée qui porte le nom lisible du serveur. */
    public const string SERVER_TITLE = 'synapse_mcp_server_title';

    /** La métadonnée que porte l'outil d'un serveur que la personne a ajouté elle-même. */
    public const string ADDED = 'synapse_mcp_added';

    private function __construct()
    {
    }

    /**
     * Le serveur distant qui sert cet outil ; nul pour un outil de l'application.
     */
    public static function serverOf(Tool $tool): ?string
    {
        $server = $tool->getMetadataValue(self::SERVER);

        return self::class === $tool->getReference()->getClass() && \is_string($server) ? $server : null;
    }

    /**
     * Si l'outil vient d'un serveur que la personne a ajouté elle-même.
     */
    public static function added(Tool $tool): bool
    {
        return self::class === $tool->getReference()->getClass() && true === $tool->getMetadataValue(self::ADDED);
    }

    /**
     * Le nom que la personne lit : celui que le serveur donne à l'outil, derrière le nom du serveur,
     * sans les signes qu'elle ne verrait pas.
     */
    public static function labelOf(Tool $tool): string
    {
        $read = static fn (string $key): string => \is_string($value = $tool->getMetadataValue($key)) ? trim((string) preg_replace('/\s+/u', ' ', Fence::undisguised($value))) : '';
        [$title, $name, $server] = [$read(self::TITLE), $read(self::NAME), $read(self::SERVER_TITLE)];
        $label = '' !== $title ? $title : ucfirst(str_replace(['_', '-'], ' ', '' !== $name ? $name : $tool->getName()));

        return '' !== $server ? $server.' : '.$label : $label;
    }
}
