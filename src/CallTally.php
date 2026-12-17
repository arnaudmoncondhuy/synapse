<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Les appels d'un jour qui ont tout en commun : usage, modèle, région, issue et raison d'échec ;
 * combien il y en a eu, ce qu'ils ont coûté dans la monnaie des plafonds du moment, et combien de
 * temps chacun a pris.
 */
final readonly class CallTally
{
    public function __construct(
        public string $day,
        public string $purpose,
        public string $model,
        public ?string $region,
        public Outcome $outcome,
        public ?string $error,
        public int $calls,
        public Money $spent,
        /** @var list<int> en millisecondes, une par appel */
        public array $durations = [],
    ) {
    }

    /**
     * Regroupe des appels un à un, jour par jour, le plus récent d'abord.
     *
     * @param iterable<array{started_at: \DateTimeImmutable, purpose: string, model: string, region: ?string, outcome: Outcome, error: ?string, reference_cost_micros: int, reference_currency: Currency, duration_ms: int}> $calls
     *
     * @return list<self>
     */
    public static function fold(iterable $calls): array
    {
        /** @var array<string, self> $tallies */
        $tallies = [];

        foreach ($calls as $call) {
            $day = $call['started_at']->format('Y-m-d');
            $key = implode("\0", [$day, $call['purpose'], $call['model'], $call['region'] ?? '', $call['outcome']->value, $call['error'] ?? '', $call['reference_currency']->value]);
            $spent = new Money($call['reference_cost_micros'], $call['reference_currency']);
            $known = $tallies[$key] ?? null;

            $tallies[$key] = null === $known
                ? new self($day, $call['purpose'], $call['model'], $call['region'], $call['outcome'], $call['error'], 1, $spent, [$call['duration_ms']])
                : new self($day, $call['purpose'], $call['model'], $call['region'], $call['outcome'], $call['error'], $known->calls + 1, $known->spent->plus($spent), [...$known->durations, $call['duration_ms']]);
        }

        $tallies = array_values($tallies);
        usort($tallies, static fn (self $a, self $b): int => [$b->day, $a->purpose, $a->model, $a->outcome->value] <=> [$a->day, $b->purpose, $b->model, $b->outcome->value]);

        return $tallies;
    }
}
