<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Engine;

use Symfony\AI\Platform\TokenUsage\TokenUsageInterface;

/**
 * Ce que coûte un modèle, en dollars par million de tokens.
 *
 * Un dollar par million de tokens vaut un millionième de dollar par token : le coût d'un appel
 * se compte donc en entiers, sans arrondi qui dérive d'un appel à l'autre.
 */
final readonly class Price
{
    /**
     * @param float $input  ce qui est envoyé, hors cache
     * @param float $cached ce qui est envoyé et servi par le cache du fournisseur
     * @param float $output ce que le modèle écrit, réflexion comprise
     */
    public function __construct(
        public float $input,
        public float $cached,
        public float $output,
    ) {
        if ($input < 0 || $cached < 0 || $output < 0) {
            throw new \InvalidArgumentException('Un prix ne peut pas être négatif.');
        }
    }

    /**
     * Le coût d'un appel, en millionièmes de dollar. Zéro quand le fournisseur n'a rien relevé.
     */
    public function costMicros(?TokenUsageInterface $usage): int
    {
        if (null === $usage) {
            return 0;
        }

        $cached = $usage->getCachedTokens() ?? 0;
        $fresh = max(0, ($usage->getPromptTokens() ?? 0) - $cached);
        $written = ($usage->getCompletionTokens() ?? 0) + ($usage->getThinkingTokens() ?? 0);

        return (int) round($fresh * $this->input + $cached * $this->cached + $written * $this->output);
    }
}
