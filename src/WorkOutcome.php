<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Ce qu'un pas d'un travail suivi a donné.
 */
final readonly class WorkOutcome
{
    /**
     * @param string                  $words     ce que la personne lit : le résultat, où il en est, ce qu'on attend d'elle, ou pourquoi il ne se fera pas
     * @param string|null             $notes     ce que le pas laisse au suivant, à lui rendre dans {@see Work::$notes} ; nul : rien de neuf, celles d'avant valent toujours
     * @param \DateTimeImmutable|null $nextAt    quand faire le pas suivant ; toujours là pour {@see WorkState::Still}, et là seulement
     * @param bool                    $postponed vrai quand une limite de dépense a remis le pas à plus tard : il n'a pas compté, son numéro resservira
     * @param string|null             $run       l'identifiant de ses appels au journal ; nul quand rien n'est parti
     */
    public function __construct(
        public WorkState $state,
        public string $words,
        public ?string $notes = null,
        public ?\DateTimeImmutable $nextAt = null,
        public bool $postponed = false,
        public ?string $run = null,
    ) {
    }
}
