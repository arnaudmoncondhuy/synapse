<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Testing;

use ArnaudMoncondhuy\Synapse\SettingsStore;
use ArnaudMoncondhuy\Synapse\SettingsVersion;

/**
 * Des versions de réglages gardées en mémoire, pour les tests d'une application.
 */
final class InMemorySettingsStore implements SettingsStore
{
    /** @var list<SettingsVersion> de la plus ancienne à la plus récente */
    private array $versions = [];

    public function current(): ?SettingsVersion
    {
        return $this->versions[\count($this->versions) - 1] ?? null;
    }

    public function add(SettingsVersion $version): void
    {
        $this->versions[] = $version;
    }

    public function history(int $limit = 50): array
    {
        return \array_slice(array_reverse($this->versions), 0, max(0, $limit));
    }
}
