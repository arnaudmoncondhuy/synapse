<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Un texte lu à voix haute : le son, et ce que sa lecture a consommé, déjà compté au journal des
 * appels sous l'usage de la voix.
 */
final readonly class Speech
{
    /**
     * @param string $sound        les octets d'un fichier WAV
     * @param string $model        le modèle qui a parlé, sous le nom de son fournisseur
     * @param int    $inputTokens  les tokens du texte lu, comptés par le fournisseur
     * @param int    $outputTokens les tokens du son rendu
     */
    public function __construct(
        public string $sound,
        public string $model,
        public int $inputTokens = 0,
        public int $outputTokens = 0,
    ) {
    }
}
