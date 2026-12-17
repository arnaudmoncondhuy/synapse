<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Le droit qu'un outil demande : l'attribut que la sécurité de l'application doit accorder à la
 * personne pour qu'elle s'en serve. Un outil qui n'en déclare pas est ouvert à toute personne qui
 * parle à l'assistant.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final readonly class ToolPermission
{
    public function __construct(
        public string $attribute,
    ) {
    }
}
