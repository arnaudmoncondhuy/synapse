<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Fixture;

use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Receiver\ReceiverInterface;

/**
 * Une file d'un seul message, qui regarde où en sont les choses au moment où le worker le rend,
 * traité ou en échec.
 */
final class WatchedReceiver implements ReceiverInterface
{
    /** @var list<mixed> ce qu'elle a vu chaque fois que le message a été rendu */
    public array $seen = [];

    private bool $given = false;

    /**
     * @param \Closure(): mixed $look
     */
    public function __construct(private readonly \Closure $look)
    {
    }

    public function get(): iterable
    {
        if ($this->given) {
            return [];
        }

        $this->given = true;

        return [new Envelope(new \stdClass())];
    }

    public function ack(Envelope $envelope): void
    {
        $this->seen[] = ($this->look)();
    }

    public function reject(Envelope $envelope): void
    {
        $this->seen[] = ($this->look)();
    }
}
