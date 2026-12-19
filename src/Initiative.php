<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Un passage d'un réveil, tel que le journal des initiatives le garde : quand, pour qui, comment
 * il s'est fini, ce que l'assistant a dit, ou pourquoi il s'est tu.
 */
final readonly class Initiative
{
    public const int REASON_LENGTH = 500;

    /**
     * @param string|null $said   ce que l'assistant a écrit à la personne, quand il a parlé
     * @param string|null $reason pourquoi il s'est tu, ou ce qui l'a arrêté
     * @param string|null $run    la réponse, dont les appels se relisent au journal des appels
     */
    public function __construct(
        public string $id,
        public string $wake,
        public string $account,
        public \DateTimeImmutable $at,
        public InitiativeOutcome $outcome,
        public ?string $said = null,
        public ?string $reason = null,
        public ?string $run = null,
    ) {
        if ('' === $wake || mb_strlen($wake) > 64) {
            throw new \InvalidArgumentException('Le nom d\'une initiative compte de 1 à 64 caractères.');
        }

        if ('' === $account || \strlen($account) > 190) {
            throw new \InvalidArgumentException('Le compte d\'un passage compte de 1 à 190 octets.');
        }

        if ((InitiativeOutcome::Spoke === $outcome) !== (null !== $said)) {
            throw new \InvalidArgumentException('Seul un passage où l\'assistant a parlé garde ce qu\'il a dit.');
        }
    }
}
