<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Un mot qu'un réveil garde pour plus tard : il sonne à son heure, ou au départ de son lieu, une
 * seule fois ; sinon il tombe, avec sa raison.
 */
final readonly class KeptWord
{
    /**
     * @param string                  $initiative le passage qui l'a gardé
     * @param \DateTimeImmutable|null $ringAt     l'heure où il sonne ; nulle quand c'est un départ
     * @param string|null             $leaving    la clé du lieu dont le départ le fait sonner
     * @param list<string>            $about      ce dont il parle, pour l'application, comme {@see WakeWord::$about} : il tombe quand cela n'en a plus besoin
     * @param \DateTimeImmutable      $until      la fin de la journée : il tombe s'il n'a pas sonné
     * @param \DateTimeImmutable|null $rungAt     quand il a sonné
     * @param \DateTimeImmutable|null $fellAt     quand il est tombé
     * @param string|null             $fell       pourquoi il est tombé
     */
    public function __construct(
        public string $id,
        public string $wake,
        public string $account,
        public string $initiative,
        public string $text,
        public \DateTimeImmutable $keptAt,
        public ?\DateTimeImmutable $ringAt,
        public ?string $leaving,
        public array $about,
        public \DateTimeImmutable $until,
        public ?\DateTimeImmutable $rungAt = null,
        public ?\DateTimeImmutable $fellAt = null,
        public ?string $fell = null,
    ) {
        if ((null === $ringAt) === (null === $leaving)) {
            throw new \InvalidArgumentException('Un mot gardé sonne soit à une heure, soit au départ d\'un lieu.');
        }

        if ('' === $account || \strlen($account) > 190) {
            throw new \InvalidArgumentException('Le compte d\'un mot gardé compte de 1 à 190 octets.');
        }
    }

    /**
     * S'il attend encore de sonner.
     */
    public function waits(): bool
    {
        return null === $this->rungAt && null === $this->fellAt;
    }
}
