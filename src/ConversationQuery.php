<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Les fils d'un compte qu'on cherche, sur toutes ses fiches à la fois : chaque critère donné
 * restreint la recherche, un critère laissé nul ne joue pas.
 *
 * Les fils se rangent du plus récemment actif au plus ancien, puis par identifiant décroissant ;
 * ceux de la corbeille, du dernier jeté au premier. Le fil principal peut passer d'abord.
 */
final readonly class ConversationQuery
{
    /**
     * @param ThreadState             $threads        les fils où chercher : hors de la corbeille, sauf mention contraire
     * @param string|null             $subject        ceux de cette fiche seulement
     * @param bool                    $withoutSubject ceux qui ne portent sur aucune fiche seulement
     * @param \DateTimeImmutable|null $trashedBefore  ceux partis à la corbeille avant ce moment, exclu
     * @param string|null             $purpose        ceux de cet usage, par sa valeur
     * @param bool                    $mainFirst      le fil principal d'abord, puis les autres dans l'ordre
     * @param int|null                $limit          au plus tant de fils ; nul, tous
     * @param string                  $words          ceux dont le titre ou un message contient ces mots ; vides, tous
     * @param int                     $offset         sans les premiers, tant de fils
     *
     * @throws \InvalidArgumentException quand le nombre au plus n'est pas positif, que le nombre passé est négatif, ou qu'une fiche est demandée avec les fils sans fiche
     */
    public function __construct(
        public ThreadState $threads = ThreadState::Kept,
        public ?string $subject = null,
        public bool $withoutSubject = false,
        public ?\DateTimeImmutable $trashedBefore = null,
        public ?string $purpose = null,
        public bool $mainFirst = false,
        public ?int $limit = null,
        public string $words = '',
        public int $offset = 0,
    ) {
        if (null !== $limit && $limit < 1) {
            throw new \InvalidArgumentException('Une recherche de fils en rend au moins un.');
        }

        if ($offset < 0) {
            throw new \InvalidArgumentException('Une recherche de fils commence au premier, ou plus loin.');
        }

        if (null !== $subject && $withoutSubject) {
            throw new \InvalidArgumentException('Un fil porte sur une fiche, ou sur aucune : pas les deux.');
        }
    }

    /**
     * Si ce fil répond à la recherche ; le compte et les mots, eux, se jugent à part.
     */
    public function matches(Conversation $conversation): bool
    {
        return $this->threads->admits($conversation)
            && (null === $this->subject || $this->subject === $conversation->subject)
            && (!$this->withoutSubject || null === $conversation->subject)
            && (null === $this->trashedBefore || (null !== $conversation->trashedAt && $conversation->trashedAt < $this->trashedBefore))
            && (null === $this->purpose || $this->purpose === $conversation->purpose);
    }

    /**
     * Ces fils rangés comme la recherche le demande, et coupés au nombre au plus.
     *
     * @param list<Conversation> $conversations
     *
     * @return list<Conversation>
     */
    public function ordered(array $conversations): array
    {
        $trashed = ThreadState::Trashed === $this->threads;
        usort($conversations, fn (Conversation $a, Conversation $b): int => [$this->mainFirst && $b->main, $trashed ? $b->trashedAt : $b->lastActiveAt, $b->id] <=> [$this->mainFirst && $a->main, $trashed ? $a->trashedAt : $a->lastActiveAt, $a->id]);

        return \array_slice($conversations, $this->offset, $this->limit);
    }
}
