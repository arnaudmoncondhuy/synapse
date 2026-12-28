<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Testing;

use ArnaudMoncondhuy\Synapse\PromptStore;
use ArnaudMoncondhuy\Synapse\PromptVersion;

/**
 * Des versions de consignes gardées en mémoire, pour les tests d'une application.
 */
final class InMemoryPromptStore implements PromptStore
{
    /** @var list<PromptVersion> de la plus ancienne à la plus récente */
    private array $versions = [];

    public function current(): array
    {
        return array_column($this->versions, null, 'prompt');
    }

    public function add(PromptVersion $version): void
    {
        $this->versions[] = $version;
    }

    public function history(string $prompt, int $limit = 50): array
    {
        $versions = array_filter($this->versions, static fn (PromptVersion $version): bool => $version->prompt === $prompt);

        return \array_slice(array_reverse($versions), 0, max(0, $limit));
    }
}
