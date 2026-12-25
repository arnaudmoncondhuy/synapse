<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Une tâche de l'IA, telle que l'application la déclare : l'usage sous lequel elle appelle le
 * modèle, ce qui la lance, combien d'appels elle fait d'un passage, ce qu'elle écrit, et ce que son
 * passage envoie à la suite (un message, sous le nom que le journal lui donne comme origine).
 *
 * L'onglet « Carte » compare ces suites à ce que le journal voit : un appel dont l'origine a pour
 * parent le passage d'une tâche est une suite de cette tâche, déclarée ou non.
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
     * @param list<string>  $launches ce que son passage envoie à la suite : le nom des messages, tel
     *                                que le journal les garde comme origine
     * @param list<string>  $writes   ce qu'elle écrit ou change, en quelques mots chacun
     */
    public function __construct(
        public Purpose $purpose,
        public array $triggers = [],
        public Turns $turns = new Turns(),
        ?string $name = null,
        public ?string $label = null,
        public ?string $about = null,
        public array $launches = [],
        public array $writes = [],
    ) {
        $this->name = null === $name || '' === trim($name) ? (string) $purpose->value : trim($name);

        if (mb_strlen($this->name) > self::NAME_LENGTH) {
            throw new \InvalidArgumentException(\sprintf('Le nom d\'une tâche compte au plus %d caractères.', self::NAME_LENGTH));
        }

        foreach ($launches as $launch) {
            if ('' === trim($launch) || mb_strlen($launch) > Origin::NAME_LENGTH) {
                throw new \InvalidArgumentException(\sprintf('Ce qu\'une tâche envoie à la suite se nomme, en %d caractères au plus.', Origin::NAME_LENGTH));
            }
        }

        foreach ($writes as $write) {
            if ('' === trim($write)) {
                throw new \InvalidArgumentException('Ce qu\'une tâche écrit se dit en quelques mots.');
            }
        }
    }

    /**
     * Si un appel parti de cette origine est passé par cette tâche : un de ses déclencheurs porte
     * ce message ou cette commande, quel que soit son cas.
     */
    public function passesThrough(string $origin): bool
    {
        foreach ($this->triggers as $trigger) {
            if ($trigger->isClock() ? $trigger->command === $origin : $trigger->event === $origin) {
                return true;
            }
        }

        return false;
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
