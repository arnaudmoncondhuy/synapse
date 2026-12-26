<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Fixture;

use Psr\Log\AbstractLogger;

/**
 * Un journal qui garde chaque ligne, avec son contexte tel qu'il s'écrirait.
 */
final class HeardLogs extends AbstractLogger
{
    /** @var list<string> */
    public array $lines = [];

    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $this->lines[] = $message.' '.json_encode(array_map(static fn (mixed $value): mixed => $value instanceof \Throwable ? (string) $value : $value, $context), \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE);
    }
}
