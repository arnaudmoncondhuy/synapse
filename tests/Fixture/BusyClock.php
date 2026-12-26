<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Fixture;

use Symfony\Component\Clock\ClockInterface;

/**
 * Une horloge d'essai pendant le sommeil de laquelle il se passe quelque chose.
 */
final readonly class BusyClock implements ClockInterface
{
    /**
     * @param \Closure(): void $meanwhile
     */
    public function __construct(
        private ClockInterface $clock,
        private \Closure $meanwhile,
    ) {
    }

    public function sleep(float|int $seconds): void
    {
        $this->clock->sleep($seconds);
        ($this->meanwhile)();
    }

    public function now(): \DateTimeImmutable
    {
        return $this->clock->now();
    }

    public function withTimeZone(\DateTimeZone|string $timezone): static
    {
        return new self($this->clock->withTimeZone($timezone), $this->meanwhile);
    }
}
