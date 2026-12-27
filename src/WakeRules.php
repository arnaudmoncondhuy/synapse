<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Les bornes d'un réveil à deux étages, que l'application règle : des valeurs de départ, à ajuster
 * aux essais.
 */
final readonly class WakeRules
{
    /**
     * @param int|null          $gap          les minutes au moins entre deux regards, sauf pour un moment qui passe tôt ; nul : pas d'écart
     * @param int|null          $words        les mots dits ou gardés par jour, au plus ; nul : pas de borne
     * @param int|null          $waiting      les mots gardés qui attendent à la fois, au plus ; nul : pas de borne
     * @param int               $reads        les outils de lecture ouverts en une réflexion, au plus
     * @param int               $handCalls    les appels de chaque main prêtée en une réflexion, au plus
     * @param int               $leadLength   la piste du premier tri passée à la réflexion, en caractères au plus
     * @param int               $textLength   ce que l'assistant dit, en caractères au plus
     * @param list<string>|null $tools        les seuls outils de lecture de la réflexion, par leur nom ; nul : tous ceux que la personne prête
     * @param int               $triageTokens ce que le premier tri est compté envoyer au moins, pour l'estimer avant l'appel ; un message plus gros se compte à sa taille
     * @param int               $stepTokens   ce qu'une étape de la réflexion est comptée envoyer au moins après la première, qui se compte à sa taille, pour l'estimer avant l'appel
     * @param int               $thinkTokens  ce que la réflexion entière envoie d'ordinaire au plus, pour l'estimer avant de la commencer ; ce qu'il lui faut pour partir et décider compte quand il coûte plus
     * @param int               $maxTokens    ce que le modèle écrit au plus à chaque appel, hors la réflexion d'un modèle qui réfléchit toujours
     * @param int|null          $stepOutput   ce qu'un appel écrit d'ordinaire au plus, réflexion comprise, pour l'estimer avant l'appel ; nul : tout ce qu'il a le droit d'écrire. Le plafond d'écriture envoyé au modèle n'en dépend pas
     */
    public function __construct(
        public ?int $gap = 20,
        public ?int $words = 3,
        public ?int $waiting = 2,
        public int $reads = 6,
        public int $handCalls = 3,
        public int $leadLength = 300,
        public int $textLength = 600,
        public ?array $tools = null,
        public int $triageTokens = 6000,
        public int $stepTokens = 15000,
        public int $thinkTokens = 40000,
        public int $maxTokens = 4000,
        public ?int $stepOutput = null,
    ) {
        foreach (['gap' => $gap, 'words' => $words, 'waiting' => $waiting, 'reads' => $reads, 'handCalls' => $handCalls] as $name => $value) {
            if (null !== $value && $value < 0) {
                throw new \InvalidArgumentException(\sprintf('La borne « %s » d\'un réveil ne peut pas être négative.', $name));
            }
        }

        foreach (['leadLength' => $leadLength, 'textLength' => $textLength, 'triageTokens' => $triageTokens, 'stepTokens' => $stepTokens, 'thinkTokens' => $thinkTokens, 'maxTokens' => $maxTokens, 'stepOutput' => $stepOutput ?? 1] as $name => $value) {
            if ($value < 1) {
                throw new \InvalidArgumentException(\sprintf('La borne « %s » d\'un réveil compte au moins 1.', $name));
            }
        }
    }
}
