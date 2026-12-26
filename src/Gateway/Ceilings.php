<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Gateway;

use ArnaudMoncondhuy\Synapse\CallGrouping;
use ArnaudMoncondhuy\Synapse\CallLog;
use ArnaudMoncondhuy\Synapse\CallQuery;
use ArnaudMoncondhuy\Synapse\CeilingReached;
use ArnaudMoncondhuy\Synapse\Currency;
use ArnaudMoncondhuy\Synapse\Money;
use ArnaudMoncondhuy\Synapse\NoSettings;
use ArnaudMoncondhuy\Synapse\Outcome;
use ArnaudMoncondhuy\Synapse\Purpose;
use ArnaudMoncondhuy\Synapse\Settings;
use ArnaudMoncondhuy\Synapse\SettingsStore;
use Psr\Clock\ClockInterface;

/**
 * Les plafonds de dépense par jour : un pour tous les usages, un par usage qui en déclare, et les
 * mêmes pour chaque personne (`ceilings.accounts`), qui peut aussi en avoir un par mois ; la réserve
 * du plafond du jour, gardée pour certains usages ou étages ; et le frein d'une personne, qui compte
 * ses appels partis dans l'heure.
 *
 * Le jour et le mois sont ceux du fuseau de l'horloge de l'application. Un plafond se compare à ce qui a
 * déjà été dépensé, plus ce que l'appel annonce pouvoir coûter au plus : sans estimation, l'appel
 * qui franchit le plafond part encore, celui d'après est refusé. Hors de la réserve, le plafond du
 * jour s'arrête à la réserve.
 */
final readonly class Ceilings
{
    public function __construct(
        private CallLog $log,
        private ClockInterface $clock,
        private ?SettingsStore $settings = null,
    ) {
    }

    /**
     * @param Money|null  $estimate ce que l'appel peut coûter au plus, dans la monnaie des plafonds
     * @param string|null $stage    l'étage de l'usage, pour la réserve
     *
     * @throws CeilingReached
     */
    public function check(Settings $settings, Purpose $purpose, ?string $account = null, ?Money $estimate = null, ?string $stage = null): void
    {
        $hourly = $settings->personHourlyCalls();

        if (null !== $hourly && null !== $account) {
            $since = $this->clock->now()->modify('-1 hour');
            $made = $this->log->count(new CallQuery(since: $since, account: $account)) - $this->log->count(new CallQuery(outcome: Outcome::Refused, since: $since, account: $account));

            if ($made >= $hourly) {
                throw CeilingReached::personRate($hourly);
            }
        }

        $startOfDay = $this->startOfDay();
        $reference = $settings->exchange->reference;
        $estimate ??= Money::zero($reference);

        if (null !== $settings->daily) {
            $spent = $this->log->spentSince($startOfDay, $reference);
            $reserve = $settings->reserve();

            if (null !== $reserve && !$settings->mayUseReserve($purpose, $stage)) {
                $open = new Money(max(0, $settings->daily->micros - $reserve->micros), $reference);

                if ($spent->plus($estimate)->isAtLeast($open)) {
                    throw CeilingReached::reserved($spent, $open, $reserve);
                }
            }

            if ($spent->plus($estimate)->isAtLeast($settings->daily)) {
                throw CeilingReached::daily($spent, $settings->daily);
            }
        }

        $ceiling = $settings->ceilingFor($purpose);

        if (null !== $ceiling) {
            $spent = $this->log->spentSince($startOfDay, $reference, $purpose);

            if ($spent->plus($estimate)->isAtLeast($ceiling)) {
                throw CeilingReached::dailyFor($purpose, $spent, $ceiling);
            }
        }

        if (null === $account) {
            return;
        }

        $mine = $settings->accountDaily();

        if (null !== $mine) {
            $spent = $this->spentBy(null, $account, $reference);

            if ($spent->plus($estimate)->isAtLeast($mine)) {
                throw CeilingReached::account($spent, $mine);
            }
        }

        $mine = $settings->accountCeilingFor($purpose);

        if (null !== $mine) {
            $spent = $this->spentBy($purpose, $account, $reference);

            if ($spent->plus($estimate)->isAtLeast($mine)) {
                throw CeilingReached::accountFor($purpose, $spent, $mine);
            }
        }

        $mine = $settings->accountMonthly();

        if (null !== $mine) {
            $spent = $this->spentInMonthBy($account, $reference);

            if ($spent->plus($estimate)->isAtLeast($mine)) {
                throw CeilingReached::accountMonthly($spent, $mine);
            }
        }
    }

    /**
     * Le plafond qui refuserait maintenant un appel de cet usage, qui peut coûter au plus cette
     * somme, ou nul quand il partirait. Rien ne s'écrit au journal.
     *
     * @param float|Money|null $estimate ce que l'appel peut coûter au plus ; un nombre se lit dans la monnaie des plafonds
     *
     * @throws NoSettings quand le paquet n'a pas de réglages
     */
    public function refusal(Purpose $purpose, float|Money|null $estimate = null, ?string $account = null, ?string $stage = null): ?CeilingReached
    {
        $settings = $this->current();

        try {
            $this->check($settings, $purpose, $account, self::moneyOf($estimate, $settings), $stage);
        } catch (CeilingReached $refusal) {
            return $refusal;
        }

        return null;
    }

    /**
     * Si un appel de cet usage, qui peut coûter au plus cette somme, partirait maintenant : la même
     * question que la porte pose avant chaque appel, pour qu'une tâche renonce avant de préparer son
     * travail. Rien ne s'écrit au journal.
     *
     * @param float|Money|null $estimate ce que l'appel peut coûter au plus ; un nombre se lit dans la monnaie des plafonds
     *
     * @throws NoSettings quand le paquet n'a pas de réglages
     */
    public function affords(Purpose $purpose, float|Money|null $estimate = null, ?string $account = null, ?string $stage = null): bool
    {
        return null === $this->refusal($purpose, $estimate, $account, $stage);
    }

    /**
     * Le plafond qui refuserait maintenant un appel de cet usage tenu de laisser cette part de ses
     * plafonds du jour à d'autres appels du même usage — le plafond de l'usage, et celui de la
     * personne pour cet usage —, ou nul quand il partirait sans y toucher : avec une part de 0,1, il
     * s'arrête dès que la dépense du jour atteint les neuf dixièmes. Un usage sans plafond à lui ne
     * garde rien. Les autres plafonds ne sont pas regardés ici : la porte les tient à chaque appel.
     * Rien ne s'écrit au journal.
     *
     * @param float $share la part gardée, entre 0 (rien) et 1 (tout)
     *
     * @throws NoSettings quand le paquet n'a pas de réglages
     */
    public function shareRefusal(Purpose $purpose, float $share, ?string $account = null): ?CeilingReached
    {
        if ($share <= 0.0) {
            return null;
        }

        $settings = $this->current();
        $reference = $settings->exchange->reference;
        $share = min(1.0, $share);
        $ceiling = $settings->ceilingFor($purpose);

        if (null !== $ceiling) {
            $kept = self::part($ceiling, $share);
            $spent = $this->log->spentSince($this->startOfDay(), $reference, $purpose);

            if ($spent->plus($kept)->isAtLeast($ceiling)) {
                return CeilingReached::keptFor($purpose, $spent, $ceiling, $kept);
            }
        }

        $mine = null === $account ? null : $settings->accountCeilingFor($purpose);

        if (null === $account || null === $mine) {
            return null;
        }

        $kept = self::part($mine, $share);
        $spent = $this->spentBy($purpose, $account, $reference);

        return $spent->plus($kept)->isAtLeast($mine) ? CeilingReached::keptFor($purpose, $spent, $mine, $kept, person: true) : null;
    }

    /**
     * Ce qui a été dépensé aujourd'hui, dans la monnaie des plafonds : en tout, pour un usage, pour
     * une personne, ou pour les deux à la fois. Les refus et les échecs ne coûtent rien.
     *
     * @throws NoSettings quand le paquet n'a pas de réglages
     */
    public function spentToday(?Purpose $purpose = null, ?string $account = null): Money
    {
        $reference = $this->current()->exchange->reference;

        if (null === $account) {
            return $this->log->spentSince($this->startOfDay(), $reference, $purpose);
        }

        return $this->spentBy($purpose, $account, $reference);
    }

    /**
     * Ce qu'une personne a dépensé aujourd'hui, pour un usage ou pour tous, dans cette monnaie.
     */
    private function spentBy(?Purpose $purpose, string $account, Currency $reference): Money
    {
        $spent = Money::zero($reference);
        $offset = 0;

        do {
            $records = $this->log->search(new CallQuery(purpose: null === $purpose ? null : (string) $purpose->value, since: $this->startOfDay(), account: $account), 500, $offset);

            foreach ($records as $record) {
                if ($record->referenceCurrency === $reference) {
                    $spent = $spent->plus(new Money($record->referenceCostMicros, $reference));
                }
            }

            $offset += 500;
        } while (500 === \count($records));

        return $spent;
    }

    /**
     * Ce qu'une personne a dépensé depuis le début du mois, tous usages ensemble, dans la monnaie
     * des plafonds.
     *
     * @throws NoSettings quand le paquet n'a pas de réglages
     */
    public function spentThisMonth(string $account): Money
    {
        return $this->spentInMonthBy($account, $this->current()->exchange->reference);
    }

    private function spentInMonthBy(string $account, Currency $reference): Money
    {
        $spent = Money::zero($reference);

        foreach ($this->log->breakdown(new CallQuery(since: $this->startOfMonth(), account: $account), CallGrouping::Account) as $group) {
            if ($group->spent->currency === $reference) {
                $spent = $spent->plus($group->spent);
            }
        }

        return $spent;
    }

    /**
     * Une estimation donnée à la porte, dans la monnaie des plafonds.
     */
    public static function moneyOf(float|Money|null $estimate, Settings $settings): ?Money
    {
        return match (true) {
            null === $estimate => null,
            $estimate instanceof Money => $settings->exchange->toReference($estimate),
            default => Money::of(max(0.0, $estimate), $settings->exchange->reference),
        };
    }

    private static function part(Money $ceiling, float $share): Money
    {
        return new Money((int) round($ceiling->micros * $share), $ceiling->currency);
    }

    public function startOfDay(): \DateTimeImmutable
    {
        return $this->clock->now()->setTime(0, 0);
    }

    public function startOfMonth(): \DateTimeImmutable
    {
        return $this->startOfDay()->modify('first day of this month');
    }

    private function current(): Settings
    {
        $settings = $this->settings?->current()?->settings();

        return $settings ?? throw NoSettings::yet();
    }
}
