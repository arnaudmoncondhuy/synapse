<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Une question laissée à la personne hors de la discussion, qu'elle lira et à laquelle elle
 * répondra quand elle voudra : l'application la montre où elle veut (un accueil, une
 * notification), avec les réponses toutes faites qu'elle propose.
 */
final readonly class Question
{
    public const int LENGTH = 500;

    public const int ANSWER_LENGTH = 2000;

    public const int WHY_LENGTH = 300;

    public const int CHOICES = 4;

    public const int CHOICE_LENGTH = 60;

    /**
     * @param list<string>            $choices    les réponses toutes faites, deux à quatre, ou aucune
     * @param string|null             $subject    le sujet de l'application auquel elle se rattache : une note, un dossier
     * @param string|null             $reason     pourquoi elle se pose, pour qui relit
     * @param \DateTimeImmutable|null $laterUntil remise à plus tard jusqu'à ce moment
     * @param string|null             $closedWhy  ce qui l'a fermée, quand ce n'est pas une réponse
     */
    public function __construct(
        public string $id,
        public string $account,
        public string $text,
        public \DateTimeImmutable $askedAt,
        public array $choices = [],
        public ?string $subject = null,
        public ?string $reason = null,
        public ?\DateTimeImmutable $laterUntil = null,
        public ?string $answer = null,
        public ?\DateTimeImmutable $closedAt = null,
        public ?QuestionClosing $closedAs = null,
        public ?string $closedWhy = null,
    ) {
        if ('' === $account || \strlen($account) > 190) {
            throw new \InvalidArgumentException('Le compte d\'une question compte de 1 à 190 octets.');
        }

        if ('' === trim($text) || mb_strlen($text) > self::LENGTH) {
            throw new \InvalidArgumentException(\sprintf('Une question compte de 1 à %d caractères.', self::LENGTH));
        }

        if ((null === $closedAt) !== (null === $closedAs)) {
            throw new \InvalidArgumentException('Une question fermée dit quand et comment.');
        }
    }

    public function isOpen(): bool
    {
        return null === $this->closedAt;
    }

    /**
     * Ouverte, et pas remise à plus tard à ce moment : à montrer.
     */
    public function shownAt(\DateTimeImmutable $moment): bool
    {
        return $this->isOpen() && (null === $this->laterUntil || $this->laterUntil <= $moment);
    }
}
