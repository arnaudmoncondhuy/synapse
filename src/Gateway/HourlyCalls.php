<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Gateway;

use ArnaudMoncondhuy\Synapse\CallGrouping;
use ArnaudMoncondhuy\Synapse\CallLog;
use ArnaudMoncondhuy\Synapse\CallQuery;
use ArnaudMoncondhuy\Synapse\Outcome;
use ArnaudMoncondhuy\Synapse\ProviderFailure;
use ArnaudMoncondhuy\Synapse\Settings;

/**
 * Les appels au modèle qu'une personne a faits sur la dernière heure, tels que les compte sa limite.
 *
 * Un appel refusé par une limite ne compte pas. Un quota atteint ne compte pas non plus pour un
 * usage qui redemande le même modèle ({@see \ArnaudMoncondhuy\Synapse\QuotaRetry}) : la personne n'a
 * demandé qu'une fois.
 *
 * @internal
 */
final readonly class HourlyCalls
{
    private const int PAGE = 500;

    public function __construct(private CallLog $log)
    {
    }

    public function of(string $account, Settings $settings, \DateTimeImmutable $now): int
    {
        $since = $now->modify('-1 hour');

        return $this->log->count(new CallQuery(since: $since, account: $account))
            - $this->log->count(new CallQuery(outcome: Outcome::Refused, since: $since, account: $account))
            - array_sum($this->quotaTries($settings, $since, $account));
    }

    /**
     * Le plus d'appels qu'une même personne a faits.
     */
    public function most(Settings $settings, \DateTimeImmutable $now): int
    {
        $since = $now->modify('-1 hour');
        $made = [];

        foreach ($this->log->breakdown(new CallQuery(since: $since), CallGrouping::Account) as $group) {
            $made[$group->key] = $group->calls;
        }

        foreach ($this->log->breakdown(new CallQuery(outcome: Outcome::Refused, since: $since), CallGrouping::Account) as $group) {
            $made[$group->key] = ($made[$group->key] ?? 0) - $group->calls;
        }

        foreach ($this->quotaTries($settings, $since) as $account => $tries) {
            $made[$account] = ($made[$account] ?? 0) - $tries;
        }

        unset($made['']);

        return [] === $made ? 0 : max(0, max($made));
    }

    /**
     * @return array<array-key, int> par compte, vide pour un appel sans compte
     */
    private function quotaTries(Settings $settings, \DateTimeImmutable $since, ?string $account = null): array
    {
        $tries = [];

        foreach ($settings->purposesRetryingQuota() as $purpose) {
            $offset = 0;

            do {
                $records = $this->log->search(new CallQuery(purpose: $purpose, outcome: Outcome::Failed, since: $since, account: $account), self::PAGE, $offset);

                foreach ($records as $record) {
                    if (ProviderFailure::RateLimited->value === $record->error) {
                        $tries[$record->account ?? ''] = ($tries[$record->account ?? ''] ?? 0) + 1;
                    }
                }

                $offset += self::PAGE;
            } while (self::PAGE === \count($records));
        }

        return $tries;
    }
}
