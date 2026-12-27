<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * La mémoire simple posée sur les faits : une note est un fait que la personne a écrit, ou
 * qu'elle a accepté quand l'assistant le lui proposait ; elle la relit, la voit, et l'oublie.
 *
 * Oublier une note la ferme sans l'effacer. Ce que relit une réponse, ce que voit la personne, ce
 * sont les faits qui valent et se montrent ({@see Fact::isShown()}) — ceux qu'elle a écrits comme
 * ceux que l'application a retenus pour elle — sauf ceux qui s'appuient sur une source qui ne se
 * confie plus.
 */
final readonly class FactMemories implements Memories
{
    public const string FORGOTTEN = 'Oubliée par la personne.';

    /** @var \Closure(): \DateTimeImmutable */
    private \Closure $now;

    /**
     * @param ?\Closure(): \DateTimeImmutable $now l'heure qu'il est ; celle de PHP par défaut
     */
    public function __construct(
        private Facts $facts,
        private ?EvidenceResolver $resolver = null,
        ?\Closure $now = null,
    ) {
        $this->now = $now ?? static fn (): \DateTimeImmutable => new \DateTimeImmutable();
    }

    public function add(Memory $memory): void
    {
        $proof = MemoryOrigin::Typed === $memory->origin ? Evidence::said($memory->text) : Evidence::accepted($memory->text);

        $this->facts->save(Fact::retained(
            $memory->id,
            $memory->scope,
            $memory->account,
            $memory->subject,
            $memory->author,
            $memory->text,
            MemoryOrigin::Typed === $memory->origin ? 'Écrite par la personne.' : 'Proposée par l\'assistant, acceptée par la personne.',
            FactCertainty::Sure,
            [$proof],
            FactOrigin::Person,
            $memory->at,
        ));
    }

    public function recall(?string $account, ?string $subject, int $limit = Memory::RECALLED): array
    {
        if (null === $account && null === $subject) {
            return [];
        }

        $kept = [];

        // Un peu plus que demandé : les pistes et ce qui ne se confie plus laissent leur place.
        foreach ($this->facts->recall($account, $subject, 2 * $limit + 10) as $fact) {
            if (\count($kept) < $limit && $this->shown($fact)) {
                $kept[] = self::memoryOf($fact);
            }
        }

        return $kept;
    }

    public function of(string $account): array
    {
        $facts = array_values(array_filter($this->facts->ofAccount($account), $this->shown(...)));
        usort($facts, static fn (Fact $a, Fact $b): int => [$b->createdAt, $b->id] <=> [$a->createdAt, $a->id]);

        return array_map(self::memoryOf(...), $facts);
    }

    public function forget(string $id, string $account): bool
    {
        $fact = $this->facts->get(strtolower($id));

        if (null === $fact || $fact->isClosed() || !$fact->belongsTo($account)) {
            return false;
        }

        $now = ($this->now)();
        // La note en dernier : un oubli interrompu se recommence.
        $this->forgetMergedInto($fact->id, $account, $now);
        $this->facts->save($fact->closed(self::FORGOTTEN, $now));

        return true;
    }

    /**
     * Oublie aussi les faits fondus dans celui-ci, de proche en proche : ils disent la même chose.
     */
    private function forgetMergedInto(string $id, string $account, \DateTimeImmutable $now): void
    {
        $closed = array_filter($this->facts->ofAccount($account, true), static fn (Fact $fact): bool => $fact->isClosed());
        $into = [$id];

        while (null !== $target = array_shift($into)) {
            foreach ($closed as $key => $fact) {
                if ($fact->replacedBy === $target) {
                    unset($closed[$key]);
                    $this->facts->save($fact->closed(self::FORGOTTEN, $now, $target));
                    $into[] = $fact->id;
                }
            }
        }
    }

    /**
     * La note qu'un fait est pour la mémoire simple.
     */
    public static function memoryOf(Fact $fact): Memory
    {
        $accepted = [] !== array_filter($fact->shown(), static fn (Evidence $proof): bool => EvidenceKinds::ACCEPTED === $proof->kind)
            || FactOrigin::Assistant === $fact->origin;

        return new Memory(
            $fact->id,
            $fact->scope,
            $fact->account,
            $fact->subject,
            mb_substr($fact->statement, 0, Memory::MAX_LENGTH),
            $accepted ? MemoryOrigin::Accepted : MemoryOrigin::Typed,
            $fact->author,
            $fact->createdAt,
            $fact->certainty,
            $fact->reliability(),
        );
    }

    private function shown(Fact $fact): bool
    {
        if (!$fact->isShown()) {
            return false;
        }

        $account = $fact->account ?? $fact->author;

        if (null === $this->resolver || null === $account) {
            return true;
        }

        foreach ($fact->evidence as $proof) {
            if ($this->resolver->withholds($account, $proof)) {
                return false;
            }
        }

        return true;
    }
}
