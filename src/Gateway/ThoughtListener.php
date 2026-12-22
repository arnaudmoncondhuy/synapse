<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Gateway;

use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Result\Stream\AbstractStreamListener;
use Symfony\AI\Platform\Result\Stream\CompleteEvent;

/**
 * Donne, à la fin d'un flux, le message entier que ses morceaux ont fait.
 *
 * @internal
 */
final class ThoughtListener extends AbstractStreamListener
{
    /**
     * @param \Closure(AssistantMessage): void $learn
     */
    public function __construct(
        private readonly \Closure $learn,
    ) {
    }

    public function onComplete(CompleteEvent $event): void
    {
        ($this->learn)($event->getResult()->getAssistantMessage());
    }
}
