<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Gateway;

use Symfony\AI\Platform\Result\Stream\AbstractStreamListener;
use Symfony\AI\Platform\Result\Stream\Delta\TextDelta;
use Symfony\AI\Platform\Result\Stream\Delta\ToolCallComplete;
use Symfony\AI\Platform\Result\Stream\DeltaEvent;

/**
 * Relève, morceau après morceau, ce qu'une réponse en flux écrit et les outils qu'elle demande,
 * pour sa trace et pour le journal.
 *
 * @internal
 */
final class TraceCollector extends AbstractStreamListener
{
    public function __construct(
        private readonly TraceDraft $draft,
    ) {
    }

    public function onDelta(DeltaEvent $event): void
    {
        $delta = $event->getDelta();

        if ($delta instanceof TextDelta) {
            $this->draft->streamed .= $delta->getText();
        } elseif ($delta instanceof ToolCallComplete) {
            $this->draft->streamedToolCalls = [...$this->draft->streamedToolCalls, ...array_values($delta->getToolCalls())];
        }
    }
}
