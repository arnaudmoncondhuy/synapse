<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Une rafale de demandes du même travail, qui ne se fera qu'une fois quand elle s'arrête : la
 * dernière demande, son ticket, et le moment de la première.
 */
final readonly class Burst
{
    /**
     * @param string $key    ce qui est à refaire : « recalcul:compte-42 »
     * @param string $ticket le ticket de la dernière demande, seule à faire le travail
     */
    public function __construct(
        public string $key,
        public string $ticket,
        public \DateTimeImmutable $startedAt,
        public \DateTimeImmutable $requestedAt,
    ) {
        if ('' === $key || \strlen($key) > 190) {
            throw new \InvalidArgumentException('La clé d\'une rafale compte de 1 à 190 octets.');
        }
    }
}
