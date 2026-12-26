<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Un morceau de la mémoire où l'on cherche : un bout d'une chose que l'application garde (une note,
 * un mail, un fait, un message), avec la date de la chose et un titre qui dit d'où il vient. Son
 * texte est déjà sûr — sans secret — : il peut partir chez le fournisseur des empreintes.
 *
 * Ce qui fait un morceau est l'affaire de l'application ; un fait du paquet se découpe par
 * {@see Memory\FactChunks}.
 */
final readonly class MemoryChunk
{
    /** La sorte de source des faits du paquet. */
    public const string FACT = 'fact';

    /** Le titre le plus long qui se range. */
    public const int MAX_TITLE = 300;

    /**
     * @param string $source   sa sorte de source, dans les mots de l'application (« note », « mail »)
     * @param string $sourceId l'identifiant de la chose dont il est tiré, sans « | »
     * @param int    $part     son rang dans cette chose, à partir de 0
     * @param bool   $bySense  faux pour ce qui ne se cherche que par les mots (des lettres d'information) : leur sens noierait le reste
     */
    public function __construct(
        public string $source,
        public string $sourceId,
        public int $part,
        public \DateTimeImmutable $at,
        public string $title,
        public string $text,
        public bool $bySense = true,
    ) {
        if (1 !== preg_match('/^[a-z][a-z0-9_]{0,15}$/', $source)) {
            throw new \InvalidArgumentException(\sprintf('Une sorte de source se nomme en lettres minuscules, chiffres et « _ », 16 au plus : « %s ».', $source));
        }

        if ('' === $sourceId || $part < 0) {
            throw new \InvalidArgumentException('Un morceau désigne sa source et son rang.');
        }

        if (str_contains($sourceId, '|')) {
            throw new \InvalidArgumentException(\sprintf('L\'identifiant d\'une source ne porte pas de « | », qui sépare les parties de sa clé : « %s ».', $sourceId));
        }
    }

    /** Ce qui le désigne parmi les morceaux d'un compte : « source|identifiant|rang ». */
    public function key(): string
    {
        return $this->source.'|'.$this->sourceId.'|'.$this->part;
    }

    /** Ce qui, s'il change, fait refaire le morceau et son empreinte. */
    public function digest(): string
    {
        return md5($this->at->format(\DATE_ATOM)."\n".mb_substr($this->title, 0, self::MAX_TITLE)."\n".$this->text."\n".($this->bySense ? '1' : '0'));
    }
}
