<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Testing;

use ArnaudMoncondhuy\Synapse\Actor;
use ArnaudMoncondhuy\Synapse\Gate;
use ArnaudMoncondhuy\Synapse\UnknownActor;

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
     * @param list<string>          $unknown  les identifiants des comptes que l'application ne connaît pas
     */
    public function __construct(
        private readonly array $refusals = [],
        private readonly array $unknown = [],
    ) {
    }

    public function during(Actor $actor, \Closure $work): mixed
    {
        if (\in_array($actor->identifier, $this->unknown, true)) {
            throw UnknownActor::of($actor->identifier);
        }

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
