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
 *
 * Un compte a au plus un fil principal, qui ne porte sur aucune fiche : celui où va ce qui se dit
 * sans nommer de fil, et où l'application écrit ce qu'elle a préparé.
 */
final readonly class Conversation
{
    public const int TITLE_LENGTH = 120;

    public const int DOING_LENGTH = 80;

    public const int FAILURE_LENGTH = 255;

    /** Le nom que montre un fil chiffré dont le nom ne se déchiffre pas. */
    public const string UNREADABLE_TITLE = 'Conversation illisible';

    /** Ce qui tient la place d'un résumé chiffré qui ne se déchiffre pas. */
    public const string UNREADABLE_SUMMARY = 'Le résumé du début de la conversation ne peut plus être lu.';

    /**
     * @param int|null                  $summaryThrough la place du dernier message que le résumé couvre
     * @param array<string, mixed>|null $paused         la réponse arrêtée sur des gestes, de quoi la reprendre
     * @param string|null               $pace           l'allure que la personne a choisie pour ce fil, ou nulle pour celle de l'usage
     * @param \DateTimeImmutable|null   $unreadSince    depuis quand la réponse attend d'être lue, ou nul quand la personne l'a vue
     * @param string|null               $failure        la phrase qui dit pourquoi la dernière réponse faite hors de la requête n'a pas pu se faire, à montrer telle quelle
     * @param bool                      $main           le fil principal de son compte : celui où va ce qui se dit sans nommer de fil
     * @param TitleSource|null          $titleSource    d'où vient le titre ; nul quand le fil n'en a pas, ou ne le sait pas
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
        public bool $main = false,
        public ?TitleSource $titleSource = null,
    ) {
        if (mb_strlen($title) > self::TITLE_LENGTH) {
            throw new \InvalidArgumentException(\sprintf('Le titre d\'une conversation compte au plus %d caractères.', self::TITLE_LENGTH));
        }
    }

    /**
     * Le fil prend ce titre ; un titre vide laisse le prochain message lui en donner un.
     */
    public function titled(string $title, TitleSource $source = TitleSource::Chosen): self
    {
        return new self($this->id, $this->account, $this->subject, $this->purpose, $title, $this->createdAt, $this->lastActiveAt, $this->trashedAt, $this->summary, $this->summaryThrough, $this->doing, $this->doingSince, $this->paused, $this->pace, $this->unreadSince, $this->failure, $this->main, '' === $title ? null : $source);
    }

    /**
     * Le fil sert désormais cet usage : celui que l'application lui donne aujourd'hui.
     */
    public function serving(string $purpose): self
    {
        return new self($this->id, $this->account, $this->subject, $purpose, $this->title, $this->createdAt, $this->lastActiveAt, $this->trashedAt, $this->summary, $this->summaryThrough, $this->doing, $this->doingSince, $this->paused, $this->pace, $this->unreadSince, $this->failure, $this->main, $this->titleSource);
    }

    public function activeAt(\DateTimeImmutable $at): self
    {
        return new self($this->id, $this->account, $this->subject, $this->purpose, $this->title, $this->createdAt, $at, $this->trashedAt, $this->summary, $this->summaryThrough, $this->doing, $this->doingSince, $this->paused, $this->pace, $this->unreadSince, $this->failure, $this->main, $this->titleSource);
    }

    /**
     * Le fil va à la corbeille, ou en revient quand le moment est nul. Mis à la corbeille, il cesse
     * d'être le fil principal, et ne le redevient pas en revenant.
     */
    public function trashed(?\DateTimeImmutable $at): self
    {
        return new self($this->id, $this->account, $this->subject, $this->purpose, $this->title, $this->createdAt, $this->lastActiveAt, $at, $this->summary, $this->summaryThrough, $this->doing, $this->doingSince, $this->paused, $this->pace, $this->unreadSince, $this->failure, $this->main && null === $at, $this->titleSource);
    }

    public function summarized(string $summary, int $through): self
    {
        return new self($this->id, $this->account, $this->subject, $this->purpose, $this->title, $this->createdAt, $this->lastActiveAt, $this->trashedAt, $summary, $through, $this->doing, $this->doingSince, $this->paused, $this->pace, $this->unreadSince, $this->failure, $this->main, $this->titleSource);
    }

    public function doing(?string $step, ?\DateTimeImmutable $since): self
    {
        return new self($this->id, $this->account, $this->subject, $this->purpose, $this->title, $this->createdAt, $this->lastActiveAt, $this->trashedAt, $this->summary, $this->summaryThrough, null === $step ? null : mb_substr($step, 0, self::DOING_LENGTH), null === $step ? null : $since, $this->paused, $this->pace, $this->unreadSince, $this->failure, $this->main, $this->titleSource);
    }

    /**
     * @param array<string, mixed>|null $paused
     */
    public function paused(?array $paused): self
    {
        return new self($this->id, $this->account, $this->subject, $this->purpose, $this->title, $this->createdAt, $this->lastActiveAt, $this->trashedAt, $this->summary, $this->summaryThrough, $this->doing, $this->doingSince, $paused, $this->pace, $this->unreadSince, $this->failure, $this->main, $this->titleSource);
    }

    /**
     * Le fil répond désormais à cette allure, ou à celle de son usage quand elle est nulle.
     */
    public function pacing(?string $pace): self
    {
        return new self($this->id, $this->account, $this->subject, $this->purpose, $this->title, $this->createdAt, $this->lastActiveAt, $this->trashedAt, $this->summary, $this->summaryThrough, $this->doing, $this->doingSince, $this->paused, $pace, $this->unreadSince, $this->failure, $this->main, $this->titleSource);
    }

    /**
     * Une réponse vient de s'achever : elle attend d'être lue.
     */
    public function unread(\DateTimeImmutable $since): self
    {
        return new self($this->id, $this->account, $this->subject, $this->purpose, $this->title, $this->createdAt, $this->lastActiveAt, $this->trashedAt, $this->summary, $this->summaryThrough, $this->doing, $this->doingSince, $this->paused, $this->pace, $since, $this->failure, $this->main, $this->titleSource);
    }

    /**
     * La personne a vu la dernière réponse du fil.
     */
    public function read(): self
    {
        return new self($this->id, $this->account, $this->subject, $this->purpose, $this->title, $this->createdAt, $this->lastActiveAt, $this->trashedAt, $this->summary, $this->summaryThrough, $this->doing, $this->doingSince, $this->paused, $this->pace, null, $this->failure, $this->main, $this->titleSource);
    }

    /**
     * La réponse faite hors de la requête de la personne n'a pas pu se faire, pour cette raison ;
     * nulle, rien n'a échoué.
     */
    public function failing(?string $failure): self
    {
        return new self($this->id, $this->account, $this->subject, $this->purpose, $this->title, $this->createdAt, $this->lastActiveAt, $this->trashedAt, $this->summary, $this->summaryThrough, $this->doing, $this->doingSince, $this->paused, $this->pace, $this->unreadSince, null === $failure ? null : mb_substr($failure, 0, self::FAILURE_LENGTH), $this->main, $this->titleSource);
    }

    /**
     * Le fil devient le fil principal de son compte, ou cesse de l'être.
     */
    public function asMain(bool $main): self
    {
        return new self($this->id, $this->account, $this->subject, $this->purpose, $this->title, $this->createdAt, $this->lastActiveAt, $this->trashedAt, $this->summary, $this->summaryThrough, $this->doing, $this->doingSince, $this->paused, $this->pace, $this->unreadSince, $this->failure, $main, $this->titleSource);
    }

    public function hasUnread(): bool
    {
        return null !== $this->unreadSince;
    }
}
