<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Agent;

use ArnaudMoncondhuy\Synapse\SetBy;

/**
 * Qui agit en ce moment, pour qu'un même outil, servi à l'assistant et au serveur MCP, note qui a
 * fixé ce qu'il écrit ({@see \ArnaudMoncondhuy\Synapse\FieldOrigins}) : un service relié pendant un
 * appel du serveur MCP, l'assistant pendant une réponse (réveils et tâches compris), la personne
 * sinon. L'application qui travaille seule, hors d'une réponse, le dit par {@see self::during()}.
 */
final class Authorship
{
    private ?SetBy $declared = null;

    public function __construct(
        private readonly ?RunScope $scope = null,
    ) {
    }

    public function current(): SetBy
    {
        return $this->declared ?? (null !== $this->scope?->purpose() ? SetBy::Assistant : SetBy::Person);
    }

    /**
     * @template T
     *
     * @param \Closure(): T $work
     *
     * @return T
     */
    public function during(SetBy $by, \Closure $work): mixed
    {
        $before = $this->declared;
        $this->declared = $by;

        try {
            return $work();
        } finally {
            $this->declared = $before;
        }
    }

    public function reset(): void
    {
        $this->declared = null;
    }
}
