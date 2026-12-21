<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Un geste fait, compté pour sa limite : son nom, pour qui, et quand.
 */
final readonly class GestureMade
{
    public function __construct(
        public string $id,
        public string $gesture,
        public ?string $account,
        public \DateTimeImmutable $doneAt,
    ) {
    }
}
