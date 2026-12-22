<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Les bornes d'un pas de travail suivi, que l'application règle : des valeurs de départ, à ajuster
 * aux essais.
 */
final readonly class WorkRules
{
    /**
     * @param int               $soonest     les minutes au moins avant le pas suivant
     * @param int               $latest      les minutes au plus avant le pas suivant
     * @param int               $reads       les outils ouverts en un pas, au plus ; les allers-retours permis à l'usage par les réglages bornent aussi le pas
     * @param int               $textLength  ce que la personne lit, en caractères au plus
     * @param int               $notesLength les notes d'un pas pour le suivant, en caractères au plus
     * @param int               $notesRead   toutes les notes relues par un pas, en caractères au plus ; les plus récentes l'emportent
     * @param list<string>|null $tools       les seuls outils du pas, par leur nom ; nul : tous ceux de lecture que la personne prête
     * @param int               $stepTokens  ce qu'un pas envoie d'ordinaire, pour l'estimer avant de le commencer
     * @param int               $stepOutput  ce qu'un pas écrit d'ordinaire, réflexion comprise, pour l'estimer avant de le commencer
     */
    public function __construct(
        public int $soonest = 60,
        public int $latest = 10_080,
        public int $reads = 8,
        public int $textLength = 4000,
        public int $notesLength = 3000,
        public int $notesRead = 9000,
        public ?array $tools = null,
        public int $stepTokens = 15_000,
        public int $stepOutput = 4000,
    ) {
        foreach (['soonest' => $soonest, 'textLength' => $textLength, 'notesLength' => $notesLength, 'notesRead' => $notesRead, 'stepTokens' => $stepTokens, 'stepOutput' => $stepOutput] as $name => $value) {
            if ($value < 1) {
                throw new \InvalidArgumentException(\sprintf('La borne « %s » d\'un travail suivi compte au moins 1.', $name));
            }
        }

        if ($reads < 0) {
            throw new \InvalidArgumentException('La borne « reads » d\'un travail suivi ne peut pas être négative.');
        }

        if ($latest < $soonest) {
            throw new \InvalidArgumentException('Le pas suivant d\'un travail suivi ne peut pas venir au plus tard avant de pouvoir venir au plus tôt.');
        }
    }
}
