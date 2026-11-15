<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Au nom de qui un travail agit : une personne, ou un compte de service.
 *
 * L'identifiant est celui que l'application donne à ses comptes. Le moteur ne lui prête aucun
 * droit : c'est le juge des droits de l'application qui dit ce que ce compte peut faire.
 */
final readonly class Actor
{
    private function __construct(
        public string $identifier,
        public bool $isService,
    ) {
        if ('' === $identifier) {
            throw new \InvalidArgumentException('Un acteur a forcément un identifiant.');
        }
    }

    public static function person(string $identifier): self
    {
        return new self($identifier, false);
    }

    /**
     * Un compte que l'application se donne à elle-même, pour un travail que personne ne regarde.
     */
    public static function service(string $identifier): self
    {
        return new self($identifier, true);
    }
}
