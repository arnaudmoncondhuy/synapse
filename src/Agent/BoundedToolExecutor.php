<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Agent;

use Symfony\AI\Agent\Toolbox\ToolExecutorInterface;
use Symfony\AI\Agent\Toolbox\ToolResult;

/**
 * Les outils qu'un aller-retour du modèle réclame d'un coup, au plus {@see self::CALLS_PER_ROUND}.
 *
 * Les suivants ne s'exécutent pas, et le modèle l'apprend dans leur réponse, pour les redemander
 * au tour suivant s'ils servent encore. Un modèle détourné par ce qu'il lit ne peut donc pas lancer
 * cent lectures ou cent écritures d'un seul tour.
 *
 * @internal
 */
final readonly class BoundedToolExecutor implements ToolExecutorInterface
{
    public const int CALLS_PER_ROUND = 10;

    public function __construct(
        private ToolExecutorInterface $inner,
    ) {
    }

    public function execute(array $toolCalls): \Generator
    {
        $toolCalls = array_values($toolCalls);
        $results = yield from $this->inner->execute(\array_slice($toolCalls, 0, self::CALLS_PER_ROUND));

        foreach (\array_slice($toolCalls, self::CALLS_PER_ROUND) as $toolCall) {
            $results[] = new ToolResult($toolCall, \sprintf('Pas fait : un tour demande au plus %d outils à la fois. Redemande celui-ci au tour suivant s\'il sert encore.', self::CALLS_PER_ROUND));
        }

        return $results;
    }
}
