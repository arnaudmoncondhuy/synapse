<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Memory;

use ArnaudMoncondhuy\Synapse\Fact;
use ArnaudMoncondhuy\Synapse\FactMemories;
use ArnaudMoncondhuy\Synapse\FactStatus;
use ArnaudMoncondhuy\Synapse\MemoryChunk;
use ArnaudMoncondhuy\Synapse\MemoryScope;

/**
 * Les morceaux de la mémoire que donne un fait du paquet : ce que l'assistant sait, avec sa
 * certitude, d'où il vient et ses dates ; un fait fermé dit qu'il ne vaut plus, depuis quand et
 * pourquoi, pour que son histoire se cherche. Un fait que la personne a écarté, ou
 * une note qu'elle a oubliée, n'y entre pas.
 */
final readonly class FactChunks
{
    private const string WHEN = 'd/m/Y H:i';

    /**
     * @param string $timezone le fuseau des dates écrites dans les morceaux
     */
    public function __construct(
        private string $timezone = 'Europe/Paris',
    ) {
    }

    /**
     * @return list<MemoryChunk>
     */
    public function of(Fact $fact): array
    {
        if (FactStatus::Rejected === $fact->status || FactMemories::FORGOTTEN === $fact->closedWhy) {
            return [];
        }

        $about = [$fact->certainty->label(), $fact->reliability()->label(), 'retenu le '.$this->when($fact->createdAt), 'revu le '.$this->when($fact->updatedAt)];

        if (FactStatus::Confirmed === $fact->status) {
            $about[] = 'confirmé par la personne';
        }

        $subject = MemoryScope::Subject === $fact->scope ? ' du sujet « '.$fact->subject.' »' : '';
        $title = null === $fact->closedAt ? 'Ce que l\'assistant sait'.$subject : 'Ce que l\'assistant croyait'.$subject;
        $head = null === $fact->closedAt
            ? $title
            : $title.', qui ne vaut plus depuis le '.$this->when($fact->closedAt).(null === $fact->closedWhy || '' === $fact->closedWhy ? '' : ' ('.$fact->closedWhy.')');
        $text = $head.' ('.implode(', ', $about).') : '.$fact->statement.('' === trim($fact->reasoning) ? '' : "\nPourquoi : ".$fact->reasoning);
        $chunks = [];

        foreach (ChunkText::parts(ChunkText::safe($text)) as $part => $piece) {
            $chunks[] = new MemoryChunk(MemoryChunk::FACT, $fact->id, $part, $fact->closedAt ?? $fact->updatedAt, ChunkText::safe($title), $piece);
        }

        return $chunks;
    }

    /**
     * @param iterable<Fact> $facts
     *
     * @return iterable<MemoryChunk>
     */
    public function ofAll(iterable $facts): iterable
    {
        foreach ($facts as $fact) {
            yield from $this->of($fact);
        }
    }

    private function when(\DateTimeImmutable $at): string
    {
        return $at->setTimezone(new \DateTimeZone($this->timezone))->format(self::WHEN);
    }
}
