<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Un travail suivi, tel qu'un pas le reçoit ({@see Schedule\WorkStep}). L'application garde le
 * travail, sa file, son état et ses notes ; le paquet n'en retient rien d'un pas à l'autre.
 */
final readonly class Work
{
    /**
     * @param Purpose                 $purpose     l'usage de ses appels
     * @param string                  $account     la personne pour qui il se fait
     * @param string                  $instruction ce qu'il faut faire, dans les mots de la personne ou de l'application
     * @param string|null             $until       ce qui dit qu'il est fini, quand il guette quelque chose
     * @param int                     $step        le numéro de ce pas, à partir de 1
     * @param list<string>            $notes       les notes laissées par les pas d'avant, de la plus ancienne à la plus récente
     * @param \DateTimeImmutable|null $now         le moment du pas ; nul : maintenant. Les limites de dépense gardent leur horloge
     * @param string                  $manner      les mots de l'application : qui est l'assistant, comment il s'adresse à la personne
     * @param string|null             $subject     la fiche dont il parle, pour les outils et le journal des appels
     */
    public function __construct(
        public Purpose $purpose,
        public string $account,
        public string $title,
        public string $instruction,
        public ?string $until = null,
        public int $step = 1,
        public array $notes = [],
        public ?\DateTimeImmutable $now = null,
        public string $manner = '',
        public ?string $subject = null,
        public WorkRules $rules = new WorkRules(),
    ) {
        if ('' === trim($account) || '' === trim($instruction)) {
            throw new \InvalidArgumentException('Un travail suivi se fait pour quelqu\'un, et dit ce qu\'il faut faire.');
        }

        if ($step < 1) {
            throw new \InvalidArgumentException('Les pas d\'un travail suivi se comptent à partir de 1.');
        }
    }
}
