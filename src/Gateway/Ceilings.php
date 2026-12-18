<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Gateway;

use ArnaudMoncondhuy\Synapse\CallLog;
use ArnaudMoncondhuy\Synapse\CallQuery;
use ArnaudMoncondhuy\Synapse\CeilingReached;
use ArnaudMoncondhuy\Synapse\Outcome;
use ArnaudMoncondhuy\Synapse\Purpose;
use ArnaudMoncondhuy\Synapse\Settings;
use Psr\Clock\ClockInterface;

/**
 * Les plafonds de dépense par jour : un pour tous les usages, et un par usage qui en déclare ; et
 * le frein d'une personne, qui compte ses appels partis dans l'heure.
 *
 * Le jour est celui du fuseau de l'horloge de l'application. Un plafond se compare à ce qui a
 * déjà été dépensé : l'appel qui le franchit part encore, celui d'après est refusé.
 */
final readonly class Ceilings
{
    public function __construct(
        private CallLog $log,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws CeilingReached
     */
    public function check(Settings $settings, Purpose $purpose, ?string $account = null): void
    {
        $hourly = $settings->personHourlyCalls();

        if (null !== $hourly && null !== $account) {
            $since = $this->clock->now()->modify('-1 hour');
            $made = $this->log->count(new CallQuery(since: $since, account: $account)) - $this->log->count(new CallQuery(outcome: Outcome::Refused, since: $since, account: $account));

            if ($made >= $hourly) {
                throw CeilingReached::personRate($hourly);
            }
        }

        $startOfDay = $this->clock->now()->setTime(0, 0);
        $reference = $settings->exchange->reference;

        if (null !== $settings->daily) {
            $spent = $this->log->spentSince($startOfDay, $reference);

            if ($spent->isAtLeast($settings->daily)) {
                throw CeilingReached::daily($spent, $settings->daily);
            }
        }

        $ceiling = $settings->ceilingFor($purpose);

        if (null !== $ceiling) {
            $spent = $this->log->spentSince($startOfDay, $reference, $purpose);

            if ($spent->isAtLeast($ceiling)) {
                throw CeilingReached::dailyFor($purpose, $spent, $ceiling);
            }
        }
    }
}
