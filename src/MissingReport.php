<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Ce que le modèle a signalé lui manquer pour aider : un outil, une donnée, un geste.
 */
final class MissingReport
{
    public const int MAX_LENGTH = 1000;

    public function __construct(
        public readonly string $id,
        public readonly \DateTimeImmutable $reportedAt,
        public readonly string $text,
        public readonly ?string $purpose,
        public readonly ?string $account,
        public readonly ?string $run,
    ) {
    }
}
