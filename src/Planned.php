<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Une chose qui va se passer toute seule pour une personne, telle qu'elle la lit : son nom, quand
 * elle viendra, à quelle fréquence, et si la personne peut l'arrêter.
 */
final readonly class Planned
{
    /**
     * @param string                  $source    le nom de la source qui l'annonce ({@see PlannedSource::name()})
     * @param string                  $id        son identifiant dans cette source, pour l'arrêter
     * @param string                  $title     son nom, tel que la personne le lit
     * @param \DateTimeImmutable|null $at        sa prochaine heure ; nulle quand elle attend autre chose qu'une heure
     * @param string|null             $frequency sa fréquence en français (« chaque jour », « tous les 3 jours ») ; nulle quand elle ne vient qu'une fois. {@see Trigger::inWords()} dit une durée en mots
     * @param string|null             $leaving   la clé du lieu dont le départ la déclenche, que l'application sait nommer
     * @param bool                    $stoppable si la personne peut l'arrêter
     */
    public function __construct(
        public string $source,
        public string $id,
        public string $title,
        public ?\DateTimeImmutable $at = null,
        public ?string $frequency = null,
        public ?string $leaving = null,
        public bool $stoppable = false,
    ) {
        if ('' === trim($title)) {
            throw new \InvalidArgumentException('Ce qui est prévu porte un nom que la personne peut lire.');
        }

        if (null === $at && null === $frequency && null === $leaving) {
            throw new \InvalidArgumentException('Ce qui est prévu dit au moins une heure, une fréquence ou un départ.');
        }
    }
}
