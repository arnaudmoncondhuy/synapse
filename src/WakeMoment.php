<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Ce qui réveille un réveil à deux étages : une heure de la journée, ou un événement que
 * l'application signale (la personne a changé de lieu, des mails sont arrivés, elle a ouvert
 * l'application).
 */
final readonly class WakeMoment
{
    public const int NAME_LENGTH = 64;

    /**
     * @param string $name  son nom stable, celui du journal : « quiet », « place_change »
     * @param string $told  ce que l'assistant lit de ce qui le réveille, après « Tu te réveilles parce que »
     * @param bool   $again il regarde même quand la situation n'a pas changé depuis son dernier regard : le temps qui passe est un élément nouveau
     * @param bool   $early il passe aussi la nuit, avant le début de la journée et sans attendre l'écart entre deux réveils ; ce qu'il dit attend le début de la journée
     */
    public function __construct(
        public string $name,
        public string $told,
        public bool $again = false,
        public bool $early = false,
    ) {
        if ('' === $name || mb_strlen($name) > self::NAME_LENGTH) {
            throw new \InvalidArgumentException(\sprintf('Le nom d\'un moment compte de 1 à %d caractères.', self::NAME_LENGTH));
        }
    }
}
