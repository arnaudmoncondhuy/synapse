<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Gateway;

use ArnaudMoncondhuy\Synapse\WebSource;

/**
 * Les pages trouvées sur internet par les appels d'une réponse, gardées le temps qu'elle se
 * finisse : la réponse les reprend, puis elles s'oublient.
 */
final class FoundSources
{
    /** @var array<string, list<WebSource>> */
    private array $byRun = [];

    /** @var array<string, array<string, true>> toutes leurs adresses, au-delà de celles qui se montrent */
    private array $addresses = [];

    /**
     * @param list<WebSource> $sources
     */
    public function add(string $run, array $sources): void
    {
        if ([] !== $sources) {
            $this->byRun[$run] = WebSource::distinct([...$this->byRun[$run] ?? [], ...$sources]);
        }

        foreach ($sources as $source) {
            $this->addresses[$run][$source->url] = true;
        }
    }

    /**
     * Les adresses de toutes les pages que la réponse a trouvées jusqu'ici.
     *
     * @return list<string>
     */
    public function addresses(string $run): array
    {
        return array_keys($this->addresses[$run] ?? []);
    }

    /**
     * @return list<WebSource>
     */
    public function take(string $run): array
    {
        $sources = $this->byRun[$run] ?? [];
        unset($this->byRun[$run], $this->addresses[$run]);

        return $sources;
    }

    public function reset(): void
    {
        $this->byRun = $this->addresses = [];
    }
}
