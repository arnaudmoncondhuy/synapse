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

    /**
     * @param list<WebSource> $sources
     */
    public function add(string $run, array $sources): void
    {
        if ([] !== $sources) {
            $this->byRun[$run] = WebSource::distinct([...$this->byRun[$run] ?? [], ...$sources]);
        }
    }

    /**
     * @return list<WebSource>
     */
    public function take(string $run): array
    {
        $sources = $this->byRun[$run] ?? [];
        unset($this->byRun[$run]);

        return $sources;
    }

    public function reset(): void
    {
        $this->byRun = [];
    }
}
