<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Gateway;

use ArnaudMoncondhuy\Synapse\Outcome;
use Symfony\AI\Platform\Result\Stream\AbstractStreamListener;
use Symfony\AI\Platform\Result\Stream\CompleteEvent;
use Symfony\AI\Platform\Result\Stream\DeltaEvent;
use Symfony\AI\Platform\Result\Stream\ErrorEvent;
use Symfony\AI\Platform\TokenUsage\TokenUsageAggregation;
use Symfony\AI\Platform\TokenUsage\TokenUsageInterface;

/**
 * Écrit au journal une réponse en flux, une seule fois, quelle que soit sa fin.
 *
 * Un flux qui va jusqu'au bout est noté répondu ; un flux qui casse, ou que personne ne lit
 * jusqu'au bout, est noté interrompu, pour ce qui a été relevé jusque-là : le fournisseur l'a
 * déjà facturé.
 */
final class StreamRecorder extends AbstractStreamListener
{
    private readonly TokenUsageAggregation $usage;

    private bool $written = false;

    /**
     * @param \Closure(Outcome, ?TokenUsageInterface, ?\Throwable): void $write
     */
    public function __construct(
        private readonly \Closure $write,
    ) {
        $this->usage = new TokenUsageAggregation();
    }

    public function onDelta(DeltaEvent $event): void
    {
        $delta = $event->getDelta();

        if ($delta instanceof TokenUsageInterface) {
            $this->usage->add($delta);
        }
    }

    public function onComplete(CompleteEvent $event): void
    {
        $this->write(Outcome::Answered, null);
    }

    public function onError(ErrorEvent $event): void
    {
        $this->write(Outcome::Interrupted, $event->getError());
    }

    public function __destruct()
    {
        $this->write(Outcome::Interrupted, null);
    }

    private function write(Outcome $outcome, ?\Throwable $error): void
    {
        if ($this->written) {
            return;
        }

        $this->written = true;

        ($this->write)($outcome, 0 === $this->usage->count() ? null : $this->usage, $error);
    }
}
