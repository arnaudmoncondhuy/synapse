<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Ce qu'un son dit, écrit mot pour mot, et ce que son écoute a consommé, déjà compté au journal
 * des appels sous l'usage de la transcription.
 */
final readonly class Transcript
{
    /**
     * @param string $text         les mots entendus
     * @param string $model        le modèle qui a écouté, sous le nom de son fournisseur
     * @param int    $inputTokens  les tokens du son, comptés par le fournisseur
     * @param int    $outputTokens les tokens du texte rendu
     */
    public function __construct(
        public string $text,
        public string $model,
        public int $inputTokens = 0,
        public int $outputTokens = 0,
    ) {
    }
}
