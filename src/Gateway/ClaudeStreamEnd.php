<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Gateway;

use ArnaudMoncondhuy\Synapse\UnfinishedAnswer;
use Symfony\AI\Platform\FinishReason\FinishReason;
use Symfony\AI\Platform\Result\Stream\AbstractStreamListener;
use Symfony\AI\Platform\Result\Stream\Delta\MetadataDelta;
use Symfony\AI\Platform\Result\Stream\Delta\ToolCallComplete;
use Symfony\AI\Platform\Result\Stream\DeltaEvent;

/**
 * Casse un flux de Claude dont la fin dit que la réponse n'est pas allée au bout : ce qui est
 * passé ne se prend pas pour une réponse entière, et aucun de ses outils ne se lance.
 *
 * @internal
 */
final class ClaudeStreamEnd extends AbstractStreamListener
{
    private bool $callsTools = false;

    public function __construct(
        private readonly string $model,
        private readonly bool $formatted,
    ) {
    }

    public function onDelta(DeltaEvent $event): void
    {
        $delta = $event->getDelta();

        if ($delta instanceof ToolCallComplete) {
            $this->callsTools = true;
        }

        $reason = $delta instanceof MetadataDelta && 'finish_reason' === $delta->getKey() ? $delta->getValue() : null;

        if (!$reason instanceof FinishReason) {
            return;
        }

        $cut = ClaudeAnswer::cutBy($reason->getRaw(), $this->formatted, $this->callsTools);

        if (null !== $cut) {
            throw new UnfinishedAnswer($this->model, $cut);
        }
    }
}
