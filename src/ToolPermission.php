<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Le droit qu'un outil demande : l'attribut que la sécurité de l'application doit accorder à la
 * personne pour qu'elle s'en serve, ou {@see self::ANYONE} pour un outil ouvert à toute personne
 * qui parle à l'assistant.
 *
 * Tant que l'application tient ses droits par cet attribut, un outil qui ne dit pas qui peut s'en
 * servir l'empêche de démarrer : un oubli ne passe pas pour une ouverture.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final readonly class ToolPermission
{
    public const string ANYONE = 'anyone';

    public function __construct(
        public string $attribute,
    ) {
    }
}
