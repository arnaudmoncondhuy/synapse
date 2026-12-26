<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Une famille de modèles : elle dit comment le modèle compte ce qu'il consomme, et comment il
 * entend un niveau de réflexion.
 *
 * La famille tient au modèle, pas au fournisseur qui le sert : Claude compte comme Claude, qu'il
 * passe par Anthropic ou par Vertex.
 */
enum Family: string
{
    case Gemini = 'gemini';
    case Claude = 'claude';

    /**
     * Les modèles servis par une porte compatible OpenAI : les modèles ouverts de Vertex AI, ceux
     * d'OVH. Ils ne règlent pas leur réflexion et ne cherchent pas sur internet.
     */
    case OpenAi = 'openai';

    /**
     * Si un niveau de réflexion a une traduction dans cette famille ; sinon il ne lui est pas demandé.
     */
    public function setsThinking(): bool
    {
        return self::OpenAi !== $this;
    }
}
