<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Agent;

use Symfony\AI\Agent\Toolbox\Event\ToolCallsExecuted;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Arrête la boucle d'agent après un tour d'outils qui clôt la réponse, qui laisse un geste en
 * attente d'accord, ou qui remet des fichiers au modèle.
 *
 * @internal
 */
final readonly class RunEvents implements EventDispatcherInterface
{
    public function __construct(
        private GuardedToolbox $toolbox,
    ) {
    }

    public function dispatch(object $event, ?string $eventName = null): object
    {
        if (!$event instanceof ToolCallsExecuted || $event->hasResult()) {
            return $event;
        }

        if ($this->toolbox->hasPending() || $this->toolbox->hasFiles()) {
            $event->setResult(new TextResult(''));

            return $event;
        }

        if (null !== $this->toolbox->endedBy()) {
            foreach ($event->getToolResults() as $toolResult) {
                if ($toolResult->getToolCall()->getName() === $this->toolbox->endedBy()) {
                    $result = $toolResult->getResult();
                    $event->setResult(new TextResult(\is_string($result) ? $result : (string) json_encode($result, \JSON_UNESCAPED_UNICODE)));
                }
            }
        }

        return $event;
    }
}
