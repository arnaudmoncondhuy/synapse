<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Ce qu'on cherche parmi les messages de tous les fils d'un compte : chaque critère donné restreint
 * la recherche, un critère laissé nul ne joue pas.
 *
 * Le texte d'un message, ce sont ses parties de texte ({@see ConversationMessage::$text}). Un
 * morceau s'y cherche tel qu'il est écrit, comme un LIKE dont les jokers ne jouent pas : la casse
 * suit celle que la base donne à LIKE, exacte en PostgreSQL comme en mémoire.
 *
 * Les messages se rangent par moment d'écriture, puis par fil et par place dans le fil, du plus
 * ancien au plus récent ou l'inverse.
 */
final readonly class MessageQuery
{
    public ?string $containing;

    public ?string $startingWith;

    /** @var list<string> */
    public array $excludedSubjects;

    /** @var list<string>|null */
    public ?array $ids;

    /**
     * @param MessageRole|null        $role             qui parle
     * @param string|null             $containing       un morceau que le texte contient
     * @param string|null             $startingWith     un morceau par lequel le texte commence
     * @param ThreadState             $threads          les fils où chercher : hors de la corbeille, sauf mention contraire
     * @param list<string>            $excludedSubjects les fiches dont les fils sont écartés ; un fil qui ne porte sur aucune fiche ne l'est jamais
     * @param string|null             $withData         une clé que les données jointes au message portent, avec une valeur non nulle
     * @param \DateTimeImmutable|null $since            écrit à partir de ce moment, compris
     * @param \DateTimeImmutable|null $before           écrit avant ce moment
     * @param list<string>|null       $ids              parmi ces messages ; une liste vide n'en trouve aucun
     * @param string|null             $conversation     dans ce fil seulement
     * @param bool                    $newestFirst      du plus récent au plus ancien, au lieu de l'inverse
     * @param int|null                $limit            au plus tant de messages ; nul, tous
     *
     * @throws \InvalidArgumentException quand le nombre au plus n'est pas positif
     */
    public function __construct(
        public ?MessageRole $role = null,
        ?string $containing = null,
        ?string $startingWith = null,
        public ThreadState $threads = ThreadState::Kept,
        array $excludedSubjects = [],
        public ?string $withData = null,
        public ?\DateTimeImmutable $since = null,
        public ?\DateTimeImmutable $before = null,
        ?array $ids = null,
        public ?string $conversation = null,
        public bool $newestFirst = false,
        public ?int $limit = null,
    ) {
        if (null !== $limit && $limit < 1) {
            throw new \InvalidArgumentException('Une recherche de messages en rend au moins un.');
        }

        // Un morceau vide est dans tout texte : il ne restreint rien.
        $this->containing = '' === $containing ? null : $containing;
        $this->startingWith = '' === $startingWith ? null : $startingWith;
        $this->excludedSubjects = array_values(array_unique(array_map(strval(...), $excludedSubjects)));
        $this->ids = null === $ids ? null : array_values(array_unique(array_map(strval(...), $ids)));
    }

    /**
     * Si ce message, dans ce fil, répond à la recherche ; le compte, lui, se juge à part.
     */
    public function matches(ConversationMessage $message, Conversation $conversation): bool
    {
        return $message->conversation === $conversation->id
            && $this->threads->admits($conversation)
            && (null === $conversation->subject || !\in_array($conversation->subject, $this->excludedSubjects, true))
            && (null === $this->role || $this->role === $message->role)
            && (null === $this->containing || str_contains($message->text, $this->containing))
            && (null === $this->startingWith || str_starts_with($message->text, $this->startingWith))
            && (null === $this->withData || null !== ($message->data()[$this->withData] ?? null))
            && (null === $this->since || $message->createdAt >= $this->since)
            && (null === $this->before || $message->createdAt < $this->before)
            && (null === $this->ids || \in_array($message->id, $this->ids, true))
            && (null === $this->conversation || $this->conversation === $message->conversation);
    }

    /**
     * Ces messages rangés comme la recherche le demande, et coupés au nombre au plus.
     *
     * @param list<ConversationMessage> $messages
     *
     * @return list<ConversationMessage>
     */
    public function ordered(array $messages): array
    {
        usort($messages, fn (ConversationMessage $a, ConversationMessage $b): int => ($this->newestFirst ? -1 : 1) * ([$a->createdAt, $a->conversation, $a->position] <=> [$b->createdAt, $b->conversation, $b->position]));

        return null === $this->limit ? $messages : \array_slice($messages, 0, $this->limit);
    }
}
