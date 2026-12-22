<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Schedule;

use ArnaudMoncondhuy\Synapse\Planned;
use ArnaudMoncondhuy\Synapse\PlannedSource;
use Psr\Clock\ClockInterface;

/**
 * Ce qui est prévu pour une personne : tout ce qui va se passer sans qu'elle le demande, ce que le
 * paquet passe lui-même et ce que l'application annonce, en une seule liste. L'heure se dit en mots
 * par {@see Timing::moment()}.
 *
 * Une source en panne n'est pas passée sous silence : son exception remonte, pour qu'une liste
 * incomplète ne se lise pas comme complète.
 */
final readonly class Upcoming
{
    /**
     * @param iterable<PlannedSource> $sources
     */
    public function __construct(
        private iterable $sources,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Ce qui a une heure d'abord, le plus proche en premier, puis le reste par son nom.
     *
     * @return list<Planned>
     */
    public function of(string $account): array
    {
        $now = $this->clock->now();
        $planned = [];

        foreach ($this->byName() as $name => $source) {
            foreach ($source->planned($account, $now) as $one) {
                if ($one->source !== (string) $name) {
                    throw new \LogicException(\sprintf('La source « %s » annonce une chose prévue sous le nom « %s ».', $name, $one->source));
                }

                $planned[] = $one;
            }
        }

        usort($planned, static fn (Planned $a, Planned $b): int => [null === $a->at, $a->at, $a->title, $a->id] <=> [null === $b->at, $b->at, $b->title, $b->id]);

        return $planned;
    }

    /**
     * Arrête une chose prévue de cette personne, désignée par sa source et son identifiant.
     *
     * @return bool faux quand rien n'a été arrêté
     */
    public function stop(string $account, string $source, string $id): bool
    {
        return ($this->byName()[$source] ?? null)?->stop($account, $id, $this->clock->now()) ?? false;
    }

    /**
     * @return array<string, PlannedSource>
     */
    private function byName(): array
    {
        $sources = [];

        foreach ($this->sources as $source) {
            if (isset($sources[$source->name()])) {
                throw new \LogicException(\sprintf('Deux sources de choses prévues portent le nom « %s ».', $source->name()));
            }

            $sources[$source->name()] = $source;
        }

        return $sources;
    }
}
