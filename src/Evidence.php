<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Une preuve d'un fait : sa sorte, ce qu'elle montre, la source qu'elle désigne quand elle en a une
 * (l'identifiant d'une note, d'un mail, l'adresse d'une page), et le rang de fiabilité que sa sorte
 * donne ({@see Reliability}). Une preuve se fait par {@see EvidenceKinds::proof()} ; les mots de la
 * personne par {@see said()} et {@see accepted()}, que seul le code écrit.
 *
 * Une preuve d'un énoncé que la personne a corrigé reste gardée, marquée de l'énoncé qu'elle
 * prouvait (`proved`) : elle ne se montre plus comme preuve du nouveau, mais compte encore pour ce
 * qui ne doit plus sortir (une source devenue secrète).
 */
final readonly class Evidence
{
    /** Le plus long texte d'une preuve, et la source la plus longue qu'elle désigne. */
    public const int MAX_TEXT = 2000;

    public const int MAX_SOURCE = 2000;

    public function __construct(
        public string $kind,
        public string $text,
        public ?string $source,
        public Reliability $rank,
        public ?string $proved = null,
    ) {
    }

    /** Les mots de la personne, mot pour mot : ce qu'elle a écrit d'un fait. */
    public static function said(string $text): self
    {
        return new self(EvidenceKinds::SAID, self::cut($text), null, Reliability::Person);
    }

    /** Le texte qu'elle a accepté quand l'assistant le lui proposait. */
    public static function accepted(string $text): self
    {
        return new self(EvidenceKinds::ACCEPTED, self::cut($text), null, Reliability::Person);
    }

    /** Le texte d'une preuve tel qu'il se garde : sans blancs autour, coupé. */
    public static function cut(string $text): string
    {
        return mb_substr(trim($text), 0, self::MAX_TEXT);
    }

    /** Vrai pour une preuve d'un énoncé corrigé depuis. */
    public function isSuperseded(): bool
    {
        return null !== $this->proved;
    }

    /** La même preuve, gardée comme celle de cet énoncé d'avant. */
    public function provedOnly(string $statement): self
    {
        return new self($this->kind, $this->text, $this->source, $this->rank, $statement);
    }

    /** La même preuve, avec un autre texte (vide quand sa source a été effacée pour de bon). */
    public function withText(string $text): self
    {
        return new self($this->kind, $text, $this->source, $this->rank, $this->proved);
    }

    /** Vrai quand les deux preuves disent la même chose : même sorte, même source, même texte à la casse près. */
    public function sameAs(self $other): bool
    {
        return $this->key() === $other->key();
    }

    public function key(): string
    {
        return $this->kind.'|'.($this->source ?? '').'|'.mb_strtolower(trim($this->text));
    }

    /**
     * @return array{kind: string, text: string, source?: string, proved?: string}
     */
    public function toArray(): array
    {
        return ['kind' => $this->kind, 'text' => $this->text]
            + (null === $this->source ? [] : ['source' => $this->source])
            + (null === $this->proved ? [] : ['proved' => $this->proved]);
    }
}
