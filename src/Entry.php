<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Une ligne du fil. Elle ne change plus une fois écrite.
 */
final readonly class Entry
{
    /**
     * @param int                  $sequence le rang de la ligne dans son fil, à partir de 1
     * @param array<string, mixed> $payload
     */
    public function __construct(
        public string $threadId,
        public string $runId,
        public int $sequence,
        public EntryKind $kind,
        public array $payload,
        public \DateTimeImmutable $createdAt,
    ) {
    }
}
