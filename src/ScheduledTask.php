<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Une tâche que l'assistant a posée lui-même pendant une réponse : revenir une fois, à une heure
 * dite, ou à intervalles réguliers, faire ce que dit sa consigne au nom de la personne.
 *
 * Elle passe avec les droits de la personne qui l'a posée, en lecture seule, et ce qu'elle dit
 * arrive dans la conversation d'où elle vient.
 */
final readonly class ScheduledTask
{
    public const int TITLE_LENGTH = 80;

    public const int INSTRUCTION_LENGTH = 1000;

    /**
     * @param string                  $purpose     la valeur de l'usage sous lequel elle passe
     * @param string|null             $every       l'intervalle entre deux passages, en durée ISO 8601 ; nul pour une seule fois
     * @param \DateTimeImmutable|null $nextAt      son prochain passage ; nul quand elle n'en a plus
     * @param string|null             $run         la réponse qui l'a posée, dont les appels se relisent au journal
     * @param string|null             $lastOutcome comment s'est fini son dernier passage ({@see InitiativeOutcome})
     * @param string|null             $stoppedBy   qui l'a arrêtée : le compte, ou « écran » sans compte
     */
    public function __construct(
        public string $id,
        public string $account,
        public ?string $conversation,
        public ?string $subject,
        public string $purpose,
        public string $title,
        public string $instruction,
        public ?string $every,
        public ?\DateTimeImmutable $nextAt,
        public ScheduledTaskState $state,
        public \DateTimeImmutable $createdAt,
        public ?string $run = null,
        public int $passes = 0,
        public ?\DateTimeImmutable $lastAt = null,
        public ?string $lastOutcome = null,
        public ?\DateTimeImmutable $stoppedAt = null,
        public ?string $stoppedBy = null,
    ) {
        if ('' === $account || \strlen($account) > 190) {
            throw new \InvalidArgumentException('Le compte d\'une tâche compte de 1 à 190 octets.');
        }

        if ('' === trim($title) || mb_strlen($title) > self::TITLE_LENGTH) {
            throw new \InvalidArgumentException(\sprintf('Le titre d\'une tâche compte de 1 à %d caractères.', self::TITLE_LENGTH));
        }

        if ('' === trim($instruction) || mb_strlen($instruction) > self::INSTRUCTION_LENGTH) {
            throw new \InvalidArgumentException(\sprintf('La consigne d\'une tâche compte de 1 à %d caractères.', self::INSTRUCTION_LENGTH));
        }

        if (ScheduledTaskState::Active === $state && null === $nextAt) {
            throw new \InvalidArgumentException('Une tâche en cours a un prochain passage.');
        }
    }

    public function repeats(): bool
    {
        return null !== $this->every;
    }
}
