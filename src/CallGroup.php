<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Des appels additionnés : combien, combien sans réponse, ce qu'ils ont lu et écrit, ce que le
 * cache du fournisseur leur a resservi, et ce qu'ils ont coûté dans la monnaie des plafonds du
 * moment.
 */
final readonly class CallGroup
{
    public function __construct(
        public string $key,
        public int $calls,
        public int $failed,
        public int $inputTokens,
        public int $outputTokens,
        public Money $spent,
        /** parmi les tokens lus, ceux que le cache du fournisseur a resservis, à prix réduit */
        public int $cacheReadTokens = 0,
    ) {
    }

    /**
     * Additionne des appels un à un. Deux monnaies ne s'additionnent pas : un même groupe payé en
     * deux monnaies donne deux lignes.
     *
     * @param iterable<CallRecord> $records
     *
     * @return list<self> la plus grosse dépense d'abord
     */
    public static function fold(iterable $records, CallGrouping $by): array
    {
        /** @var array<string, self> $groups */
        $groups = [];

        foreach ($records as $record) {
            $key = $by->keyOf($record);

            if (null === $key) {
                continue;
            }

            $slot = $key."\0".$record->referenceCurrency->value;
            $known = $groups[$slot] ?? new self($key, 0, 0, 0, 0, Money::zero($record->referenceCurrency));
            $groups[$slot] = new self(
                $key,
                $known->calls + 1,
                $known->failed + (Outcome::Answered === $record->outcome ? 0 : 1),
                $known->inputTokens + $record->inputTokens + $record->cacheReadTokens + $record->cacheWriteTokens,
                $known->outputTokens + $record->outputTokens + $record->thinkingTokens,
                $known->spent->plus($record->referenceCost()),
                $known->cacheReadTokens + $record->cacheReadTokens,
            );
        }

        $groups = array_values($groups);
        usort($groups, static fn (self $a, self $b): int => [$b->spent->micros, $b->calls, $a->key] <=> [$a->spent->micros, $a->calls, $b->key]);

        return $groups;
    }
}
