<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Report;

use ArnaudMoncondhuy\Synapse\CallTally;
use ArnaudMoncondhuy\Synapse\Money;
use ArnaudMoncondhuy\Synapse\Outcome;

/**
 * Ce que l'IA a fait jour par jour, tel que le rapport de la console et la page des dépenses le
 * montrent : pour chaque usage et chaque modèle, les appels, les échecs et leur raison, le temps
 * de ceux qui ont répondu, et la dépense.
 */
final class DailyReport
{
    /**
     * @param list<CallTally> $tallies
     *
     * @return array<string, list<array{purpose: string, model: string, region: ?string, calls: int, failed: int, reasons: array<string, int>, durations: list<int>, spent: list<Money>}>> par jour, le plus récent d'abord
     */
    public static function byDay(array $tallies): array
    {
        $grouped = [];

        foreach ($tallies as $tally) {
            $key = $tally->purpose."\0".$tally->model."\0".($tally->region ?? '');
            $row = $grouped[$tally->day][$key] ?? ['purpose' => $tally->purpose, 'model' => $tally->model, 'region' => $tally->region, 'calls' => 0, 'failed' => 0, 'reasons' => [], 'durations' => [], 'spent' => []];
            $row['calls'] += $tally->calls;

            if (Outcome::Answered === $tally->outcome) {
                $row['durations'] = [...$row['durations'], ...$tally->durations];
            } else {
                $reason = $tally->error ?? $tally->outcome->value;
                $row['reasons'][$reason] = ($row['reasons'][$reason] ?? 0) + $tally->calls;
                $row['failed'] += $tally->calls;
            }

            $currency = $tally->spent->currency->value;
            $row['spent'][$currency] = isset($row['spent'][$currency]) ? $row['spent'][$currency]->plus($tally->spent) : $tally->spent;
            $grouped[$tally->day][$key] = $row;
        }

        krsort($grouped);

        return array_map(static fn (array $rows): array => array_values(array_map(static function (array $row): array {
            $row['spent'] = array_values($row['spent']);

            return $row;
        }, $rows)), $grouped);
    }

    /**
     * Les dépenses d'une liste, additionnées monnaie par monnaie.
     *
     * @param iterable<Money> $amounts
     *
     * @return list<Money>
     */
    public static function total(iterable $amounts): array
    {
        $total = [];

        foreach ($amounts as $money) {
            $total[$money->currency->value] = isset($total[$money->currency->value]) ? $total[$money->currency->value]->plus($money) : $money;
        }

        return array_values($total);
    }

    /**
     * Le temps habituel, celui du milieu, et le plus long, en millisecondes ; nuls sans appel.
     *
     * @param list<int> $durations
     *
     * @return array{?int, ?int}
     */
    public static function durations(array $durations): array
    {
        if ([] === $durations) {
            return [null, null];
        }

        sort($durations);

        return [$durations[intdiv(\count($durations), 2)], $durations[\count($durations) - 1]];
    }

    /**
     * Une somme telle qu'elle se lit : deux décimales à partir d'une unité, et sous l'unité assez de
     * décimales pour en garder deux chiffres parlants, « 0,0021 USD » plutôt que « 0,00 USD ».
     *
     * @param list<Money> $amounts
     * @param int|null    $decimals un nombre fixe de décimales, à la place du choix automatique
     */
    public static function money(array $amounts, ?int $decimals = null): string
    {
        return [] === $amounts ? '0' : implode(' + ', array_map(static fn (Money $money): string => \sprintf('%s %s', number_format($money->amount(), $decimals ?? self::decimalsOf($money), ',', ' '), $money->currency->value), $amounts));
    }

    private static function decimalsOf(Money $money): int
    {
        $amount = abs($money->amount());

        if (0.0 === $amount || $amount >= 1) {
            return 2;
        }

        return min(6, max(2, 1 - (int) floor(log10($amount))));
    }

    public static function seconds(?int $milliseconds): string
    {
        return null === $milliseconds ? '—' : number_format($milliseconds / 1000, 1, ',', ' ').' s';
    }
}
