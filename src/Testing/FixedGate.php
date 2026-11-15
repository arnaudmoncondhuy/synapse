<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Testing;

use ArnaudMoncondhuy\Synapse\Actor;
use ArnaudMoncondhuy\Synapse\Gate;

/**
 * Un juge aux réponses écrites d'avance, pour éprouver un agent sans monter de droits.
 *
 * Il permet tout, sauf les outils qu'on lui dit de refuser, et retient au nom de qui il a jugé.
 */
final class FixedGate implements Gate
{
    /** @var list<string> les identifiants des acteurs sous lesquels un traitement a tourné */
    public array $actors = [];

    /**
     * @param array<string, string> $refusals la raison du refus, par nom d'outil
     */
    public function __construct(
        private readonly array $refusals = [],
    ) {
    }

    public function during(Actor $actor, \Closure $work): mixed
    {
        $this->actors[] = $actor->identifier;

        return $work();
    }

    public function refusalOf(string $tool): ?string
    {
        return $this->refusals[$tool] ?? null;
    }

    public function refusalIn(\Throwable $failure): ?string
    {
        return null;
    }
}
