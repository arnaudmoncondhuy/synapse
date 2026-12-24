<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Un passage d'un réveil, tel que le journal des initiatives le garde : quand, pour qui, comment
 * il s'est fini, ce que l'assistant a dit, ou pourquoi il s'est tu. Un réveil à deux étages y garde
 * aussi le moment qui l'a réveillé, son premier tri, le geste que sa réflexion a choisi,
 * l'empreinte de la situation regardée et ce que ses mains ont fait.
 */
final readonly class Initiative
{
    public const int REASON_LENGTH = 500;

    /** Les issues d'un passage qui gardent ce que l'assistant a dit. */
    private const array SAYING = [InitiativeOutcome::Spoke, InitiativeOutcome::Asked, InitiativeOutcome::Kept];

    /**
     * @param string|null      $said    ce que l'assistant a écrit, demandé ou gardé pour plus tard
     * @param string|null      $reason  pourquoi il a parlé, s'est tu, ou ce qui l'a arrêté
     * @param string|null      $run     la réponse, dont les appels se relisent au journal des appels
     * @param string|null      $moment  ce qui l'a réveillé, par le nom du moment
     * @param bool|null        $worth   ce qu'a jugé le premier tri : cela vaut d'y réfléchir ; vrai aussi quand le passage est allé droit à la réflexion ; nul quand il n'a rien regardé
     * @param string|null      $triage  ce que le premier tri a vu, ou pourquoi il n'a pas trié
     * @param bool|null        $urgent  ce qu'un premier tri a dit de l'urgence, quand le passage le porte ; nul sinon
     * @param WakeGesture|null $gesture le geste que la réflexion a choisi, même quand le code l'a retenu ; nul sans réflexion
     * @param string|null      $seen    l'empreinte de la situation regardée
     * @param list<string>     $made    ce que les mains prêtées ont fait, une phrase par geste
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
        public ?string $moment = null,
        public ?bool $worth = null,
        public ?string $triage = null,
        public ?bool $urgent = null,
        public ?WakeGesture $gesture = null,
        public ?string $seen = null,
        public array $made = [],
    ) {
        if ('' === $wake || mb_strlen($wake) > 64) {
            throw new \InvalidArgumentException('Le nom d\'une initiative compte de 1 à 64 caractères.');
        }

        if ('' === $account || \strlen($account) > 190) {
            throw new \InvalidArgumentException('Le compte d\'un passage compte de 1 à 190 octets.');
        }

        if (\in_array($outcome, self::SAYING, true) !== (null !== $said)) {
            throw new \InvalidArgumentException('Seul un passage où l\'assistant a parlé, demandé ou gardé un mot garde ce qu\'il a dit.');
        }

        if (null !== $moment && ('' === $moment || mb_strlen($moment) > WakeMoment::NAME_LENGTH)) {
            throw new \InvalidArgumentException(\sprintf('Le moment d\'un passage compte de 1 à %d caractères.', WakeMoment::NAME_LENGTH));
        }

        if (null !== $seen && ('' === $seen || \strlen($seen) > WakeSituation::SEEN_LENGTH)) {
            throw new \InvalidArgumentException(\sprintf('L\'empreinte d\'un passage compte de 1 à %d octets.', WakeSituation::SEEN_LENGTH));
        }
    }

    /**
     * Si l'assistant a regardé la situation à ce passage : il l'a triée, ou il est allé droit à la
     * réflexion.
     */
    public function looked(): bool
    {
        return null !== $this->worth;
    }
}
