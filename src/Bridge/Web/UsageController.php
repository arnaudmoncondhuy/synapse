<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Web;

use ArnaudMoncondhuy\Synapse\Bridge\Report\DailyReport;
use ArnaudMoncondhuy\Synapse\CallGroup;
use ArnaudMoncondhuy\Synapse\CallGrouping;
use ArnaudMoncondhuy\Synapse\CallLog;
use ArnaudMoncondhuy\Synapse\CallQuery;
use ArnaudMoncondhuy\Synapse\ChatSetup;
use ArnaudMoncondhuy\Synapse\Feature;
use ArnaudMoncondhuy\Synapse\Features;
use ArnaudMoncondhuy\Synapse\PurposeNames;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Twig\Environment;

/**
 * Ce que la personne a consommé : ses limites du moment, sa dépense sur la période, jour par jour
 * et par usage, et sa part de la dépense de toute l'application. Elle ne voit que ses propres appels ; ceux des autres
 * ne comptent que dans le total.
 *
 * Une application sans comptes n'a pas cette page.
 */
final readonly class UsageController
{
    /** Les périodes proposées, par leur valeur dans l'adresse. */
    public const array PERIODS = ['mois' => 'Ce mois', '7j' => '7 jours', '30j' => '30 jours'];

    /**
     * @param string $layout le gabarit que la page étend
     */
    public function __construct(
        private CallLog $log,
        private ChatSetup $setup,
        private ClockInterface $clock,
        private Environment $twig,
        private string $layout,
        private bool $memory = false,
        private ?Features $features = null,
        private PurposeNames $names = new PurposeNames(),
        private bool $scheduling = false,
        private ?LimitCards $limits = null,
    ) {
    }

    public function __invoke(Request $request): Response
    {
        $account = $this->setup->account() ?? throw new NotFoundHttpException();
        $period = $request->query->getString('periode');
        $period = \array_key_exists($period, self::PERIODS) ? $period : 'mois';
        $today = $this->clock->now()->setTime(0, 0);
        $since = match ($period) {
            '7j' => $today->modify('-6 days'),
            '30j' => $today->modify('-29 days'),
            default => $today->modify('first day of this month'),
        };
        $until = $today->modify('+1 day');

        $mine = new CallQuery(since: $since, until: $until, account: $account);
        $days = self::byKey($this->log->breakdown($mine, CallGrouping::Day));
        $purposes = $this->log->breakdown($mine, CallGrouping::Purpose);
        $everyone = $this->log->breakdown(new CallQuery(since: $since, until: $until), CallGrouping::Purpose);

        $spent = self::micros($purposes);
        $total = self::micros($everyone);
        $steps = [];
        $peak = max([1, ...array_map(static fn (CallGroup $group): int => $group->spent->micros, array_values($days))]);

        for ($day = $since; $day < $until; $day = $day->modify('+1 day')) {
            $group = $days[$day->format('Y-m-d')] ?? null;
            $steps[] = [
                'label' => $day->format('d/m'),
                'tick' => $day == $since || '1' === $day->format('N'),
                'percent' => null === $group ? 0 : round(100 * $group->spent->micros / $peak, 1),
                'shown' => null === $group ? 'rien' : DailyReport::money([$group->spent]),
            ];
        }

        return new Response($this->twig->render('@Synapse/usage/page.html.twig', [
            'synapse_layout' => $this->layout,
            'memory' => $this->memory,
            'wakes' => $this->scheduling || \in_array(Feature::Wakes, $this->features?->offered() ?? [], true),
            'limits' => $this->limits?->of($account) ?? ['forecast' => null, 'cards' => []],
            'periods' => self::PERIODS,
            'period' => $period,
            'since' => $since->format('d/m/Y'),
            'until' => $today->format('d/m/Y'),
            'spent' => DailyReport::money(DailyReport::total(array_map(static fn (CallGroup $group) => $group->spent, $purposes))),
            'calls' => array_sum(array_map(static fn (CallGroup $group): int => $group->calls, $purposes)),
            'total' => DailyReport::money(DailyReport::total(array_map(static fn (CallGroup $group) => $group->spent, $everyone))),
            'share' => 0 === $total ? null : (int) round(100 * $spent / $total),
            'steps' => $steps,
            'purposes' => array_map(fn (CallGroup $group): array => [
                'name' => $this->names->name($group->key),
                'calls' => $group->calls,
                'spent' => DailyReport::money([$group->spent]),
                'percent' => 0 === $spent ? 0 : round(100 * $group->spent->micros / $spent, 1),
            ], $purposes),
        ]));
    }

    /**
     * @param list<CallGroup> $groups
     *
     * @return array<string, CallGroup>
     */
    private static function byKey(array $groups): array
    {
        $keyed = [];

        foreach ($groups as $group) {
            $keyed[$group->key] = $group;
        }

        return $keyed;
    }

    /**
     * @param list<CallGroup> $groups
     */
    private static function micros(array $groups): int
    {
        return array_sum(array_map(static fn (CallGroup $group): int => $group->spent->micros, $groups));
    }
}
