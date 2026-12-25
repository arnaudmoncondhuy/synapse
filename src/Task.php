<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Une tâche de l'IA, telle que l'application la déclare : l'usage sous lequel elle appelle le
 * modèle, ce qui la lance, et combien d'appels elle fait d'un passage.
 *
 * L'onglet « Tâches » des pages de suivi la montre avec ce que le paquet sait déjà : son niveau et
 * son modèle d'après les réglages, ses appels et sa dépense de la semaine d'après le journal.
 */
final readonly class Task
{
    public const int NAME_LENGTH = 64;

    /** Le nom stable de la tâche : la valeur de son usage, sauf nom donné. */
    public string $name;

    /**
     * @param list<Trigger> $triggers ce qui la lance ; aucun, elle ne part que d'une autre tâche ou à la main
     * @param string|null   $name     son nom stable, quand plusieurs tâches partagent un usage
     * @param string|null   $label    son nom lisible, quand il n'est pas celui de son usage
     * @param string|null   $about    ce qu'elle fait, en une phrase
     */
    public function __construct(
        public Purpose $purpose,
        public array $triggers = [],
        public Turns $turns = new Turns(),
        ?string $name = null,
        public ?string $label = null,
        public ?string $about = null,
    ) {
        $this->name = null === $name || '' === trim($name) ? (string) $purpose->value : trim($name);

        if (mb_strlen($this->name) > self::NAME_LENGTH) {
            throw new \InvalidArgumentException(\sprintf('Le nom d\'une tâche compte au plus %d caractères.', self::NAME_LENGTH));
        }
    }

    /**
     * Son nom lisible : le sien, sinon celui de son usage, sinon la valeur de l'usage.
     */
    public function title(): string
    {
        if (null !== $this->label && '' !== trim($this->label)) {
            return trim($this->label);
        }

        $label = $this->purpose instanceof LabelledPurpose ? trim($this->purpose->label()) : '';

        return '' === $label ? (string) $this->purpose->value : $label;
    }

    /**
     * Le déclencheur qui a lancé un appel de cette tâche, d'après son origine au journal : celui qui
     * colle le mieux ({@see Trigger::fit()}), le premier déclaré à égalité ; nul quand aucun ne colle.
     */
    public function triggerOf(?string $origin, ?string $case = null, ?string $parent = null): ?Trigger
    {
        $best = null;
        $bestFit = 0;

        foreach ($this->triggers as $trigger) {
            $fit = $trigger->fit($origin, $case, $parent);

            if ($fit > $bestFit) {
                [$best, $bestFit] = [$trigger, $fit];
            }
        }

        return $best;
    }

    /**
     * @return list<Trigger>
     */
    public function clockTriggers(): array
    {
        return array_values(array_filter($this->triggers, static fn (Trigger $trigger): bool => $trigger->isClock()));
    }
}
