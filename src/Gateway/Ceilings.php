<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Gateway;

use ArnaudMoncondhuy\Synapse\CallLog;
use ArnaudMoncondhuy\Synapse\CeilingReached;
use ArnaudMoncondhuy\Synapse\Purpose;
use ArnaudMoncondhuy\Synapse\Settings;
use Psr\Clock\ClockInterface;

/**
 * Les plafonds de dépense par jour : un pour tous les usages, et un par usage qui en déclare.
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
    public function check(Settings $settings, Purpose $purpose): void
    {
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
