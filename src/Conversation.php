<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Un fil de discussion entre une personne et l'assistant.
 *
 * Le fil appartient au compte qui l'a ouvert, et peut porter sur une fiche de l'application. Ses
 * messages anciens se résument quand le fil devient long : le résumé remplace, pour le modèle,
 * les messages jusqu'à la place qu'il couvre. Le fil garde aussi l'étape en cours pendant que
 * l'assistant travaille, et la réponse arrêtée sur des gestes qui attendent l'accord de la
 * personne.
 */
final readonly class Conversation
{
    public const int TITLE_LENGTH = 120;

    public const int DOING_LENGTH = 80;

    public const int FAILURE_LENGTH = 255;

    /**
     * @param int|null                  $summaryThrough la place du dernier message que le résumé couvre
     * @param array<string, mixed>|null $paused         la réponse arrêtée sur des gestes, de quoi la reprendre
     * @param string|null               $pace           l'allure que la personne a choisie pour ce fil, ou nulle pour celle de l'usage
     * @param \DateTimeImmutable|null   $unreadSince    depuis quand la réponse attend d'être lue, ou nul quand la personne l'a vue
     * @param string|null               $failure        la phrase qui dit pourquoi la dernière réponse faite hors de la requête n'a pas pu se faire, à montrer telle quelle
     */
    public function __construct(
        public string $id,
        public ?string $account,
        public ?string $subject,
        public string $purpose,
        public string $title,
        public \DateTimeImmutable $createdAt,
        public \DateTimeImmutable $lastActiveAt,
        public ?\DateTimeImmutable $trashedAt = null,
        public ?string $summary = null,
        public ?int $summaryThrough = null,
        public ?string $doing = null,
        public ?\DateTimeImmutable $doingSince = null,
        public ?array $paused = null,
        public ?string $pace = null,
        public ?\DateTimeImmutable $unreadSince = null,
        public ?string $failure = null,
    ) {
        if (mb_strlen($title) > self::TITLE_LENGTH) {
            throw new \InvalidArgumentException(\sprintf('Le titre d\'une conversation compte au plus %d caractères.', self::TITLE_LENGTH));
        }
    }

    public function titled(string $title): self
    {
        return new self($this->id, $this->account, $this->subject, $this->purpose, $title, $this->createdAt, $this->lastActiveAt, $this->trashedAt, $this->summary, $this->summaryThrough, $this->doing, $this->doingSince, $this->paused, $this->pace, $this->unreadSince, $this->failure);
    }

    /**
     * Le fil sert désormais cet usage : celui que l'application lui donne aujourd'hui.
     */
    public function serving(string $purpose): self
    {
        return new self($this->id, $this->account, $this->subject, $purpose, $this->title, $this->createdAt, $this->lastActiveAt, $this->trashedAt, $this->summary, $this->summaryThrough, $this->doing, $this->doingSince, $this->paused, $this->pace, $this->unreadSince, $this->failure);
    }

    public function activeAt(\DateTimeImmutable $at): self
    {
        return new self($this->id, $this->account, $this->subject, $this->purpose, $this->title, $this->createdAt, $at, $this->trashedAt, $this->summary, $this->summaryThrough, $this->doing, $this->doingSince, $this->paused, $this->pace, $this->unreadSince, $this->failure);
    }

    public function trashed(?\DateTimeImmutable $at): self
    {
        return new self($this->id, $this->account, $this->subject, $this->purpose, $this->title, $this->createdAt, $this->lastActiveAt, $at, $this->summary, $this->summaryThrough, $this->doing, $this->doingSince, $this->paused, $this->pace, $this->unreadSince, $this->failure);
    }

    public function summarized(string $summary, int $through): self
    {
        return new self($this->id, $this->account, $this->subject, $this->purpose, $this->title, $this->createdAt, $this->lastActiveAt, $this->trashedAt, $summary, $through, $this->doing, $this->doingSince, $this->paused, $this->pace, $this->unreadSince, $this->failure);
    }

    public function doing(?string $step, ?\DateTimeImmutable $since): self
    {
        return new self($this->id, $this->account, $this->subject, $this->purpose, $this->title, $this->createdAt, $this->lastActiveAt, $this->trashedAt, $this->summary, $this->summaryThrough, null === $step ? null : mb_substr($step, 0, self::DOING_LENGTH), null === $step ? null : $since, $this->paused, $this->pace, $this->unreadSince, $this->failure);
    }

    /**
     * @param array<string, mixed>|null $paused
     */
    public function paused(?array $paused): self
    {
        return new self($this->id, $this->account, $this->subject, $this->purpose, $this->title, $this->createdAt, $this->lastActiveAt, $this->trashedAt, $this->summary, $this->summaryThrough, $this->doing, $this->doingSince, $paused, $this->pace, $this->unreadSince, $this->failure);
    }

    /**
     * Le fil répond désormais à cette allure, ou à celle de son usage quand elle est nulle.
     */
    public function pacing(?string $pace): self
    {
        return new self($this->id, $this->account, $this->subject, $this->purpose, $this->title, $this->createdAt, $this->lastActiveAt, $this->trashedAt, $this->summary, $this->summaryThrough, $this->doing, $this->doingSince, $this->paused, $pace, $this->unreadSince, $this->failure);
    }

    /**
     * Une réponse vient de s'achever : elle attend d'être lue.
     */
    public function unread(\DateTimeImmutable $since): self
    {
        return new self($this->id, $this->account, $this->subject, $this->purpose, $this->title, $this->createdAt, $this->lastActiveAt, $this->trashedAt, $this->summary, $this->summaryThrough, $this->doing, $this->doingSince, $this->paused, $this->pace, $since, $this->failure);
    }

    /**
     * La personne a vu la dernière réponse du fil.
     */
    public function read(): self
    {
        return new self($this->id, $this->account, $this->subject, $this->purpose, $this->title, $this->createdAt, $this->lastActiveAt, $this->trashedAt, $this->summary, $this->summaryThrough, $this->doing, $this->doingSince, $this->paused, $this->pace, null, $this->failure);
    }

    /**
     * La réponse faite hors de la requête de la personne n'a pas pu se faire, pour cette raison ;
     * nulle, rien n'a échoué.
     */
    public function failing(?string $failure): self
    {
        return new self($this->id, $this->account, $this->subject, $this->purpose, $this->title, $this->createdAt, $this->lastActiveAt, $this->trashedAt, $this->summary, $this->summaryThrough, $this->doing, $this->doingSince, $this->paused, $this->pace, $this->unreadSince, null === $failure ? null : mb_substr($failure, 0, self::FAILURE_LENGTH));
    }

    public function hasUnread(): bool
    {
        return null !== $this->unreadSince;
    }
}
