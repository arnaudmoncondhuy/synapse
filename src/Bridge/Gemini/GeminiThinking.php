<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Gemini;

use ArnaudMoncondhuy\Synapse\Thinking;
use ArnaudMoncondhuy\Synapse\ThinkingDialect;

/**
 * Le niveau de réflexion, dit aux modèles Gemini.
 */
final class GeminiThinking implements ThinkingDialect
{
    public static function speaksTo(string $model): bool
    {
        return str_starts_with($model, 'gemini-');
    }

    public static function optionsFor(Thinking $level): array
    {
        return ['generationConfig' => ['thinkingConfig' => ['thinkingLevel' => $level->value]]];
    }
}
