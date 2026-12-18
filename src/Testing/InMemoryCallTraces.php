<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Testing;

use ArnaudMoncondhuy\Synapse\CallTrace;
use ArnaudMoncondhuy\Synapse\CallTraces;

/**
 * Des traces en mémoire, pour les tests d'une application.
 */
final class InMemoryCallTraces implements CallTraces
{
    /** @var array<string, CallTrace> */
    private array $traces = [];

    public function record(CallTrace $trace): void
    {
        $this->traces[$trace->callId] = $trace;
    }

    public function get(string $callId): ?CallTrace
    {
        return $this->traces[$callId] ?? null;
    }

    public function purge(\DateTimeImmutable $before): int
    {
        $kept = array_filter($this->traces, static fn (CallTrace $trace): bool => $trace->recordedAt >= $before);
        $purged = \count($this->traces) - \count($kept);
        $this->traces = $kept;

        return $purged;
    }

    /**
     * @return list<CallTrace>
     */
    public function all(): array
    {
        return array_values($this->traces);
    }
}
