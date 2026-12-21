<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Web;

use ArnaudMoncondhuy\Synapse\Agent\Gesture;
use ArnaudMoncondhuy\Synapse\Agent\Labeled;
use ArnaudMoncondhuy\Synapse\Agent\NeedsFeature;
use ArnaudMoncondhuy\Synapse\Bridge\Report\DailyReport;
use ArnaudMoncondhuy\Synapse\CallGroup;
use ArnaudMoncondhuy\Synapse\CallGrouping;
use ArnaudMoncondhuy\Synapse\CallLog;
use ArnaudMoncondhuy\Synapse\CallQuery;
use ArnaudMoncondhuy\Synapse\CallRecord;
use ArnaudMoncondhuy\Synapse\CallTrace;
use ArnaudMoncondhuy\Synapse\CallTraces;
use ArnaudMoncondhuy\Synapse\Currency;
use ArnaudMoncondhuy\Synapse\Editing\FallbackGaps;
use ArnaudMoncondhuy\Synapse\Editing\KnownModel;
use ArnaudMoncondhuy\Synapse\Editing\KnownModels;
use ArnaudMoncondhuy\Synapse\Editing\SettingsEditor;
use ArnaudMoncondhuy\Synapse\Feature;
use ArnaudMoncondhuy\Synapse\FeatureMode;
use ArnaudMoncondhuy\Synapse\Features;
use ArnaudMoncondhuy\Synapse\Gateway\GestureQuota;
use ArnaudMoncondhuy\Synapse\McpCall;
use ArnaudMoncondhuy\Synapse\McpCalls;
use ArnaudMoncondhuy\Synapse\MissingReport;
use ArnaudMoncondhuy\Synapse\MissingReports;
use ArnaudMoncondhuy\Synapse\ModelRests;
use ArnaudMoncondhuy\Synapse\Money;
use ArnaudMoncondhuy\Synapse\NeedsAbilities;
use ArnaudMoncondhuy\Synapse\Outcome;
use ArnaudMoncondhuy\Synapse\PresetPurpose;
use ArnaudMoncondhuy\Synapse\ProviderFailure;
use ArnaudMoncondhuy\Synapse\Purpose;
use ArnaudMoncondhuy\Synapse\PurposeNames;
use ArnaudMoncondhuy\Synapse\Role;
use ArnaudMoncondhuy\Synapse\Settings;
use ArnaudMoncondhuy\Synapse\SettingsStore;
use ArnaudMoncondhuy\Synapse\SettingsVersion;
use ArnaudMoncondhuy\Synapse\Stage;
use ArnaudMoncondhuy\Synapse\Thinking;
use ArnaudMoncondhuy\Synapse\ToolAccess;
use ArnaudMoncondhuy\Synapse\ToolPermission;
use ArnaudMoncondhuy\Synapse\ToolPlaces;
use Psr\Clock\ClockInterface;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Platform\Tool\Tool;

/**
 * Ce que montrent les pages de suivi de l'IA, mis en mots et en chiffres prêts à afficher : les
 * gabarits ne calculent rien.
 */
final readonly class AdminScreen
{
    public const int PAGE = 50;

    /** Les périodes que la page des dépenses propose d'un clic. */
    public const array PERIODS = [['value' => '24h', 'label' => '24 heures'], ['value' => '7', 'label' => '7 jours'], ['value' => '30', 'label' => '30 jours'], ['value' => '90', 'label' => '90 jours'], ['value' => 'mois', 'label' => 'un mois'], ['value' => 'dates', 'label' => 'des dates']];

    /** Ce que le graphique des dépenses mesure. */
    public const array MEASURES = ['cout' => 'coût', 'appels' => 'appels', 'tokens' => 'volume de texte'];

    /** La période la plus longue qu'on puisse choisir, en jours. */
    public const int LONGEST = 366;

    /** Sous cette longueur, la description d'un outil est trop maigre pour que le modèle sache s'en servir. */
    public const int THIN_DESCRIPTION = 40;

    /** Ce que produit chaque niveau ou type, et pour le texte sa puissance. */
    public const array ROLES = [
        'light' => 'texte rapide',
        'standard' => 'texte courant',
        'strong' => 'texte puissant',
        'image' => 'image',
        'voice' => 'voix',
        'embedding' => 'empreintes',
    ];

    /** Le nom court de chaque niveau ou type, sous le titre de son groupe. */
    public const array SHORT_ROLES = [
        'light' => 'rapide',
        'standard' => 'courant',
        'strong' => 'puissant',
        'image' => 'image',
        'voice' => 'voix',
        'embedding' => 'empreintes',
    ];

    public const array THINKING = [
        'minimal' => 'minimale',
        'low' => 'légère',
        'medium' => 'moyenne',
        'high' => 'poussée',
    ];

    /** Pour chaque issue, son nom et le ton qui la signale. */
    public const array OUTCOMES = [
        'answered' => ['réussi', 'success'],
        'interrupted' => ['interrompu', 'warning'],
        'unreadable' => ['illisible', 'warning'],
        'failed' => ['échoué', 'danger'],
        'refused' => ['refusé : limite de dépense atteinte', 'warning'],
    ];

    /**
     * @param class-string<Purpose> $purposes
     * @param array<string, string> $toolPermissions le droit d'un outil, par son nom, quand sa classe ne le déclare pas
     */
    public function __construct(
        private CallLog $log,
        private SettingsStore $store,
        private SettingsEditor $editor,
        private MissingReports $missing,
        private ClockInterface $clock,
        private string $purposes,
        private ?CallTraces $traces = null,
        private bool $tracing = false,
        private ?ToolboxInterface $toolbox = null,
        private ?ToolAccess $access = null,
        private array $toolPermissions = [],
        private ?McpCalls $mcpCalls = null,
        private ToolPlaces $places = new ToolPlaces(),
        private ?Features $features = null,
        private PurposeNames $names = new PurposeNames(),
        private ?ModelRests $rests = null,
        private ?GestureQuota $quota = null,
    ) {
    }

    /**
     * La vue d'ensemble : la dépense du jour face à son plafond, ce que chaque usage emploie et
     * a coûté sur sept jours, ce que les réglages ont de faux, et ce qui a manqué au modèle.
     *
     * @return array<string, mixed>
     */
    public function overview(): array
    {
        $today = $this->today();
        $week = $today->modify('-6 days');
        $settings = $this->settings();
        $reference = $settings?->exchange->reference ?? Currency::Usd;
        $spentToday = $this->log->spentSince($today, $reference);
        $daily = $settings?->daily;
        $calls = $this->log->count(new CallQuery(since: $today));
        $answered = $this->log->count(new CallQuery(outcome: Outcome::Answered, since: $today));
        $perPurpose = [];

        foreach (DailyReport::byDay($this->log->tally($week)) as $rows) {
            foreach ($rows as $row) {
                $known = $perPurpose[$row['purpose']] ?? ['calls' => 0, 'failed' => 0, 'spent' => []];
                $perPurpose[$row['purpose']] = ['calls' => $known['calls'] + $row['calls'], 'failed' => $known['failed'] + $row['failed'], 'spent' => [...$known['spent'], ...$row['spent']]];
            }
        }

        $purposes = [];

        foreach ($this->purposes::cases() as $purpose) {
            $value = (string) $purpose->value;
            $route = $settings?->routeFor($purpose);
            $seen = $perPurpose[$value] ?? ['calls' => 0, 'failed' => 0, 'spent' => []];
            $purposes[] = [
                'value' => $value,
                'role' => self::ROLES[$purpose->role()->value],
                'model' => $route?->name,
                'model_id' => $route?->model,
                'region' => $route?->region,
                'thinking' => null === $route?->thinking ? null : self::THINKING[$route->thinking->value],
                'zone' => null === $settings ? null : ('eu' === $settings->zoneFor($purpose)->value ? 'Europe' : 'partout'),
                'calls' => $seen['calls'],
                'failed' => $seen['failed'],
                'failing' => self::failing($seen['calls'], $seen['failed']),
                'spent' => DailyReport::money(DailyReport::total($seen['spent'])),
            ];
            unset($perPurpose[$value]);
        }

        return [
            'today' => [
                'spent' => DailyReport::money([$spentToday]),
                'ceiling' => null === $daily ? null : DailyReport::money([$daily]),
                'percent' => null === $daily || 0 === $daily->micros ? null : min(100, (int) round($spentToday->micros * 100 / $daily->micros)),
                'calls' => $calls,
                'failed' => $calls - $answered,
            ],
            'week' => DailyReport::money([$this->log->spentSince($week, $reference)]),
            'purposes' => $purposes,
            'failing' => array_values(array_filter($purposes, static fn (array $purpose): bool => $purpose['failing'])),
            'others' => array_map(static fn (string $value, array $row): array => ['value' => $value, 'calls' => $row['calls'], 'spent' => DailyReport::money(DailyReport::total($row['spent']))], array_keys($perPurpose), $perPurpose),
            'faults' => $this->editor->faultsOfCurrent(),
            'warnings' => $this->editor->warningsOfCurrent(),
            'missing' => array_map(self::missingRow(...), $this->missing->latest(10)),
            'rests' => $this->restRows(),
        ];
    }

    /**
     * Les modèles qui échouent de suite, ceux qui sont mis de côté d'abord, chacun dit en une phrase.
     *
     * @return list<array{model: string, failures: int, resting: bool, text: string}>
     */
    public function restRows(): array
    {
        try {
            $rests = $this->rests?->all() ?? [];
        } catch (\Throwable) {
            return [];
        }

        $now = $this->clock->now();
        $rows = [];

        foreach ($rests as $rest) {
            $resting = $rest->restsAt($now);
            $rows[] = [
                'model' => $rest->model,
                'failures' => $rest->failures,
                'resting' => $resting,
                'text' => $resting && null !== $rest->until
                    ? \sprintf('%s mis de côté jusqu\'à %s après %d %s de suite (%s)', $rest->model, self::momentOf($rest->until, $now), $rest->failures, 1 === $rest->failures ? 'échec' : 'échecs', $rest->reason->describe())
                    : \sprintf('%s : %d %s de suite, le dernier à %s (%s)', $rest->model, $rest->failures, 1 === $rest->failures ? 'échec' : 'échecs', self::momentOf($rest->lastFailedAt, $now), $rest->reason->describe()),
            ];
        }

        usort($rows, static fn (array $a, array $b): int => [$b['resting'], $a['model']] <=> [$a['resting'], $b['model']]);

        return $rows;
    }

    /**
     * Rend tout de suite un modèle mis de côté : le prochain appel le réessaie.
     */
    public function retryModel(string $model): void
    {
        $this->rests?->release($model, $this->clock->now());
    }

    private static function momentOf(\DateTimeImmutable $moment, \DateTimeImmutable $now): string
    {
        $moment = $moment->setTimezone($now->getTimezone());

        return $moment->format('Y-m-d') === $now->format('Y-m-d') ? $moment->format('G \\h i') : $moment->format('d/m à G \\h i');
    }

    /** À partir de combien d'échecs sur sept jours une tâche peut être signalée en panne. */
    public const int FAILING_AT_LEAST = 3;

    /** La part d'échecs, en pour cent, à partir de laquelle une tâche est signalée en panne. */
    public const int FAILING_SHARE = 20;

    /**
     * Si une tâche est en panne : assez d'échecs, et une part assez grande de ses appels.
     */
    public static function failing(int $calls, int $failed): bool
    {
        return $failed >= self::FAILING_AT_LEAST && $failed * 100 >= $calls * self::FAILING_SHARE;
    }

    /**
     * Une page du journal, du plus récent au plus ancien.
     *
     * @return array<string, mixed>
     */
    public function calls(CallQuery $query, int $page): array
    {
        $total = $this->log->count($query);
        $pages = max(1, (int) ceil($total / self::PAGE));
        $page = min(max(1, $page), $pages);

        return [
            'calls' => array_map(self::callRow(...), $this->log->search($query, self::PAGE, ($page - 1) * self::PAGE)),
            'total' => $total,
            'page' => $page,
            'pages' => $pages,
            'purposes' => array_map(static fn (Purpose $purpose): string => (string) $purpose->value, $this->purposes::cases()),
            'models' => $this->modelNames(),
            'outcomes' => array_map(static fn (array $outcome): string => $outcome[0], self::OUTCOMES),
            'tracing' => $this->tracing,
        ];
    }

    /** Combien d'appels récents la vue par réponse regroupe au plus. */
    public const int RUN_WINDOW = 1000;

    /**
     * Les réponses que la recherche retient, la plus récente d'abord : chacune avec ses appels
     * comptés, leur durée et leur coût additionnés. Seuls les appels d'une réponse (ceux qui
     * portent un identifiant de réponse) comptent, parmi les {@see self::RUN_WINDOW} plus récents.
     *
     * @return array{runs: list<array<string, mixed>>, total: int, page: int, pages: int}
     */
    public function runs(CallQuery $query, int $page): array
    {
        /** @var array<string, list<CallRecord>> $runs */
        $runs = [];

        foreach ($this->log->search($query, self::RUN_WINDOW) as $record) {
            if (null !== $record->run) {
                $runs[$record->run][] = $record;
            }
        }

        $total = \count($runs);
        $pages = max(1, (int) ceil($total / self::PAGE));
        $page = min(max(1, $page), $pages);

        return [
            'runs' => array_values(array_map(static function (array $calls): array {
                usort($calls, static fn (CallRecord $a, CallRecord $b): int => [$a->startedAt, $a->id] <=> [$b->startedAt, $b->id]);
                $first = $calls[0];
                $failed = array_filter($calls, static fn (CallRecord $call): bool => Outcome::Answered !== $call->outcome);
                $last = $calls[\count($calls) - 1];

                return [
                    'first' => $first->id,
                    'at' => $first->startedAt->format('d/m/Y H:i:s'),
                    'day' => $first->startedAt->format('d/m'),
                    'time' => $first->startedAt->format('H:i:s'),
                    'purpose' => $first->purpose,
                    'account' => $first->account,
                    'subject' => $first->subject,
                    'calls' => \count($calls),
                    'failed' => \count($failed),
                    'answered' => Outcome::Answered === $last->outcome,
                    'duration' => DailyReport::seconds(array_sum(array_map(static fn (CallRecord $call): int => $call->durationMs, $calls))),
                    'spent' => DailyReport::money(DailyReport::total(array_map(static fn (CallRecord $call): Money => $call->referenceCost(), $calls))),
                ];
            }, \array_slice($runs, ($page - 1) * self::PAGE, self::PAGE, true))),
            'total' => $total,
            'page' => $page,
            'pages' => $pages,
        ];
    }

    /**
     * Un appel, et les autres appels de la même réponse.
     *
     * @return array<string, mixed>|null
     */
    public function call(string $id): ?array
    {
        $record = $this->log->get($id);

        if (null === $record) {
            return null;
        }

        $run = null === $record->run ? [] : $this->log->search(new CallQuery(run: $record->run), 100);
        usort($run, static fn (CallRecord $a, CallRecord $b): int => [$a->startedAt, $a->id] <=> [$b->startedAt, $b->id]);

        return [
            'call' => self::callRow($record) + [
                'role' => self::ROLES[$record->role->value],
                'cache_read' => $record->cacheReadTokens,
                'cache_write' => $record->cacheWriteTokens,
                'thinking_tokens' => $record->thinkingTokens,
                'searches' => $record->searches,
                'invoice' => DailyReport::money([$record->cost()], 6),
                'reference' => DailyReport::money([$record->referenceCost()], 6),
                'converted' => $record->cost()->currency !== $record->referenceCost()->currency,
                'account' => $record->account,
                'subject' => $record->subject,
                'run' => $record->run,
            ],
            'run' => array_map(self::callRow(...), $run),
            'served' => $this->servedAt($record->startedAt),
            'trace' => $trace = $this->traces?->get($record->id),
            'tool_results' => null === $trace ? [] : $this->toolResults($trace, $record, $run),
            'tracing' => $this->tracing,
            'run_spent' => DailyReport::money(DailyReport::total(array_map(static fn (CallRecord $call): Money => $call->referenceCost(), $run))),
        ];
    }

    /**
     * Les dépenses d'une période : le total et le rythme d'un mois, leur cours dans le temps, et
     * leur répartition par modèle, par usage, par compte et par raison d'échec.
     *
     * @param string $measure ce que le cours dans le temps mesure : une clé de {@see self::MEASURES}
     *
     * @return array<string, mixed>
     */
    public function spending(\DateTimeImmutable $since, \DateTimeImmutable $until, CallQuery $filter, string $measure): array
    {
        $query = new CallQuery($filter->purpose, null, $since, $until, null, $filter->model, $filter->account);
        $hourly = $until->getTimestamp() - $since->getTimestamp() <= 86_400;
        $grouping = $hourly ? CallGrouping::Hour : CallGrouping::Day;
        $daily = $this->settings()?->daily;
        $byTime = [];
        $sent = 0;
        $cached = 0;

        foreach ($this->log->breakdown($query, $grouping) as $group) {
            $known = $byTime[$group->key] ?? ['calls' => 0, 'tokens' => 0, 'spent' => []];
            $byTime[$group->key] = ['calls' => $known['calls'] + $group->calls, 'tokens' => $known['tokens'] + $group->inputTokens + $group->outputTokens, 'spent' => [...$known['spent'], $group->spent]];
            $sent += $group->inputTokens;
            $cached += $group->cacheReadTokens;
        }

        $steps = [];
        $step = $hourly ? $since->setTime((int) $since->format('H'), 0) : $since->setTime(0, 0);

        while ($step < $until) {
            $key = $step->format($hourly ? 'Y-m-d H:00' : 'Y-m-d');
            $seen = $byTime[$key] ?? ['calls' => 0, 'tokens' => 0, 'spent' => []];
            $spent = DailyReport::total($seen['spent']);
            $micros = array_sum(array_map(static fn (Money $money): int => $money->micros, $spent));
            $steps[] = [
                'label' => $step->format($hourly ? 'H:00' : 'd/m'),
                'value' => match ($measure) {
                    'appels' => $seen['calls'],
                    'tokens' => $seen['tokens'],
                    default => $micros,
                },
                'shown' => match ($measure) {
                    'appels' => (string) $seen['calls'],
                    'tokens' => number_format($seen['tokens'], 0, ',', ' '),
                    default => [] === $spent ? '0' : DailyReport::money($spent),
                },
                'over' => !$hourly && null !== $daily && $daily->micros > 0 && $micros >= $daily->micros,
            ];
            $step = $step->modify($hourly ? '+1 hour' : '+1 day');
        }

        $peak = max([0, ...array_map(static fn (array $step): int => $step['value'], $steps)]);
        $lineValue = 'cout' === $measure && !$hourly && null !== $daily && $daily->micros > 0 && $peak * 4 >= $daily->micros ? $daily->micros : null;
        $highest = max([1, $lineValue ?? 0, ...array_map(static fn (array $step): int => $step['value'], $steps)]);
        $every = max(1, (int) ceil(\count($steps) / 8));
        $last = \count($steps) - 1;
        $steps = array_map(static fn (int $index, array $step): array => $step + [
            'percent' => round($step['value'] * 100 / $highest, 1),
            'tick' => 0 === ($last - $index) % $every,
        ], array_keys($steps), $steps);

        $total = DailyReport::total(array_merge(...array_values(array_map(static fn (array $seen): array => $seen['spent'], $byTime))));
        $calls = array_sum(array_map(static fn (array $seen): int => $seen['calls'], $byTime));
        $days = max(1 / 24, ($until->getTimestamp() - $since->getTimestamp()) / 86_400);
        $single = 1 === \count($total) ? $total[0] : null;
        $failures = $this->groups($query, CallGrouping::Failure, 20);
        $priciest = null;

        foreach ($steps as $one) {
            if ('cout' === $measure && $one['value'] > 0 && $one['value'] > ($priciest['value'] ?? 0)) {
                $priciest = $one;
            }
        }

        $byPurpose = $this->groups($query, CallGrouping::Purpose, 20);

        return [
            'total' => DailyReport::money($total),
            'monthly' => null !== $single && $days < 30 ? DailyReport::money([new Money((int) round($single->micros / $days * 30), $single->currency)]) : null,
            'per_call' => null !== $single && $calls > 0 ? DailyReport::money([new Money(intdiv($single->micros, $calls), $single->currency)]) : null,
            'priciest' => $hourly || null === $priciest ? null : ['label' => $priciest['label'], 'shown' => $priciest['shown']],
            'calls' => $calls,
            'cached' => $sent > 0 && $cached > 0 ? max(1, (int) round($cached * 100 / $sent)) : null,
            'failed' => array_sum(array_map(static fn (array $row): int => $row['calls'], $failures)),
            'ceiling' => null === $daily ? null : DailyReport::money([$daily]),
            'line' => null === $lineValue ? null : round($lineValue * 100 / $highest, 1),
            'hourly' => $hourly,
            'steps' => $steps,
            'quiet' => [] === array_filter($steps, static fn (array $step): bool => $step['value'] > 0),
            'breakdowns' => [
                ['title' => 'Par modèle', 'alone' => 'Un seul modèle', 'narrows' => 'modele', 'rows' => $this->groups($query, CallGrouping::Model, 20)],
                ...($this->hasModules($byPurpose) ? [['title' => 'Par partie de l\'application', 'alone' => 'Une seule partie de l\'application', 'narrows' => null, 'rows' => $this->groups($query, CallGrouping::Module, 20)]] : []),
                ['title' => 'Par tâche', 'alone' => 'Une seule tâche', 'narrows' => 'usage', 'rows' => $byPurpose],
                ['title' => 'Les personnes qui dépensent le plus', 'alone' => 'Une seule personne', 'narrows' => 'compte', 'rows' => $this->groups($query, CallGrouping::Account, 10)],
            ],
            'failures' => array_map(static fn (array $row): array => $row + self::reason($row['filter']), $failures),
            'models' => $this->modelNames(),
            'purposes' => array_map(static fn (Purpose $purpose): string => (string) $purpose->value, $this->purposes::cases()),
            'periods' => self::PERIODS,
            'measures' => self::MEASURES,
            'since' => $since->format($hourly ? 'd/m/Y H:i' : 'd/m/Y'),
            'until' => $until->modify('-1 second')->format($hourly ? 'd/m/Y H:i' : 'd/m/Y'),
            'months' => array_map(fn (int $back): array => ['value' => $this->today()->modify('first day of this month')->modify(\sprintf('-%d months', $back))->format('Y-m'), 'label' => self::monthName($this->today()->modify('first day of this month')->modify(\sprintf('-%d months', $back)))], range(0, 11)),
        ];
    }

    /**
     * Pourquoi un appel n'a pas abouti, dit en clair, avec le code tel que le journal le garde.
     *
     * @return array{reason: string, code: string}
     */
    public static function reason(string $error): array
    {
        $reason = ProviderFailure::tryFrom($error)?->describe() ?? match ($error) {
            Outcome::Refused->value => 'une limite de dépense a retenu l\'appel',
            Outcome::Interrupted->value => 'la réponse s\'est arrêtée en route',
            Outcome::Unreadable->value => 'la réponse est arrivée, mais n\'a pas pu être lue',
            Outcome::Failed->value => 'le fournisseur a renvoyé une erreur',
            'UnsupportedCapability' => 'le modèle choisi ne sait pas faire ce qui était demandé : en choisir un autre pour ce préréglage, dans l\'onglet « Préréglages »',
            'NotNormalizableValueException' => 'la réponse du fournisseur n\'avait pas la forme attendue et n\'a pas pu être lue',
            default => 'une erreur imprévue',
        };

        return ['reason' => ucfirst($reason), 'code' => $error];
    }

    /**
     * Les outils que l'application propose au modèle, tels qu'il les voit : leur description, leurs
     * paramètres et le droit qu'ils demandent, avec ce qui risque de l'égarer.
     *
     * @return list<array<string, mixed>>
     */
    public function tools(): array
    {
        if (null === $this->toolbox) {
            return [];
        }

        $tools = array_map(function (Tool $tool): array {
            $class = $tool->getReference()->getClass();
            $parameters = $tool->getParameters() ?? [];
            /** @var array<string, array<string, mixed>> $properties */
            $properties = \is_array($parameters['properties'] ?? null) ? $parameters['properties'] : [];
            /** @var list<string> $required */
            $required = \is_array($parameters['required'] ?? null) ? $parameters['required'] : [];
            $permission = $this->toolPermissions[$tool->getName()] ?? self::permissionOf($class);
            $permission = ToolPermission::ANYONE === $permission ? null : $permission;
            $rows = [];
            $alerts = [];

            foreach ($properties as $name => $property) {
                $description = \is_string($property['description'] ?? null) ? trim($property['description']) : '';
                $rows[] = [
                    'name' => $name,
                    'type' => \is_string($property['type'] ?? null) ? $property['type'] : (\is_array($property['type'] ?? null) ? implode(' ou ', $property['type']) : '—'),
                    'values' => \is_array($property['enum'] ?? null) ? implode(', ', array_map(static fn (mixed $value): string => \is_scalar($value) ? (string) $value : '…', $property['enum'])) : null,
                    'required' => \in_array($name, $required, true),
                    'default' => \array_key_exists('default', $property) ? json_encode($property['default'], \JSON_UNESCAPED_UNICODE) : null,
                    'description' => $description,
                ];

                if ('' === $description) {
                    $alerts[] = \sprintf('Le paramètre « %s » n\'a pas de description : le modèle devine ce qu\'il attend.', $name);
                }
            }

            if (mb_strlen(trim($tool->getDescription())) < self::THIN_DESCRIPTION) {
                $alerts[] = 'Sa description est trop maigre pour que le modèle sache quand s\'en servir.';
            }

            $hints = $tool->getEffectHints();

            if (true === $hints->destructiveHint && true !== $hints->readOnlyHint && null === $permission) {
                $alerts[] = 'Il peut détruire, et aucun droit ne le garde.';
            }

            return [
                'name' => $tool->getName(),
                'label' => self::toolLabel($tool),
                'description' => $tool->getDescription(),
                'class' => $class.'::'.$tool->getReference()->getMethod(),
                'permission' => $permission,
                'allowed' => $this->access?->allows($tool->getName(), $class),
                'effect' => match (true) {
                    true === $hints->readOnlyHint => 'lit seulement',
                    true === $hints->destructiveHint => 'peut détruire',
                    false === $hints->destructiveHint => 'écrit',
                    default => 'effet inconnu',
                },
                'tone' => match (true) {
                    true === $hints->readOnlyHint => 'success',
                    true === $hints->destructiveHint => 'danger',
                    false === $hints->destructiveHint => 'info',
                    default => null,
                },
                'confirmed' => is_subclass_of($class, Gesture::class),
                'feature' => is_subclass_of($class, NeedsFeature::class) ? $class::feature()->label() : null,
                'switched_off' => false === $this->features?->toolOn($tool->getName()) || (is_subclass_of($class, NeedsFeature::class) && FeatureMode::Off === $this->features?->modeOf($class::feature())),
                'parameters' => $rows,
                'alerts' => $alerts,
            ];
        }, $this->toolbox->getTools());

        usort($tools, static fn (array $a, array $b): int => [[] === $a['alerts'], $a['label']] <=> [[] === $b['alerts'], $b['label']]);

        return $tools;
    }

    /**
     * Les noms des outils qu'une fonction commande : coupée, elle les retire à l'assistant.
     *
     * @return list<string>
     */
    private function toolsOfFeature(Feature $feature): array
    {
        $names = [];

        foreach ($this->toolbox?->getTools() ?? [] as $tool) {
            $class = $tool->getReference()->getClass();

            if (is_subclass_of($class, NeedsFeature::class) && $class::feature() === $feature) {
                $names[] = self::toolLabel($tool);
            }
        }

        sort($names);

        return $names;
    }

    /**
     * Les noms des outils qu'aucune fonction ne commande : ils ont leur propre réglage.
     *
     * @return list<string>
     */
    private function toolsWithoutFeature(): array
    {
        $names = [];

        foreach ($this->toolbox?->getTools() ?? [] as $tool) {
            if (!is_subclass_of($tool->getReference()->getClass(), NeedsFeature::class)) {
                $names[] = $tool->getName();
            }
        }

        sort($names);

        return $names;
    }

    /**
     * Ce que chaque outil demandé par cet appel a rendu : les derniers résultats d'outils que
     * l'appel suivant de la même réponse a envoyés au modèle, dans l'ordre des demandes. Les
     * résultats plus anciens de la conversation, qu'il renvoie aussi, n'en sont pas.
     *
     * @param list<CallRecord> $run
     *
     * @return list<?string>
     */
    private function toolResults(CallTrace $trace, CallRecord $record, array $run): array
    {
        if ([] === $trace->toolCalls) {
            return [];
        }

        $ids = array_map(static fn (CallRecord $call): string => $call->id, $run);
        $place = array_search($record->id, $ids, true);
        $next = false === $place || !isset($run[$place + 1]) ? null : $this->traces?->get($run[$place + 1]->id);
        $answers = [];

        foreach ($next->messages ?? [] as $message) {
            if ('tool' !== $message['role'] || null === $message['tool']) {
                $answers = [];

                continue;
            }

            $answers[$message['tool']][] = $message['text'];
        }

        $seen = [];

        return array_map(static function (array $asked) use ($answers, &$seen): ?string {
            $index = $seen[$asked['name']] = ($seen[$asked['name']] ?? -1) + 1;
            $all = $answers[$asked['name']] ?? [];

            return $all[$index] ?? null;
        }, $trace->toolCalls);
    }

    /**
     * @return list<array{key: string, filter: string, calls: int, failed: int, input: string, output: string, spent: string, percent: int}>
     */
    private function groups(CallQuery $query, CallGrouping $by, int $limit): array
    {
        $groups = \array_slice($this->log->breakdown($query, $by), 0, $limit);
        $highest = max([1, ...array_map(static fn (CallGroup $group): int => max($group->spent->micros, 0), $groups)]);

        return array_map(static fn (CallGroup $group): array => [
            'key' => '' === $group->key ? 'sans compte' : $group->key,
            'filter' => $group->key,
            'calls' => $group->calls,
            'failed' => $group->failed,
            'input' => number_format($group->inputTokens, 0, ',', ' '),
            'output' => number_format($group->outputTokens, 0, ',', ' '),
            'spent' => DailyReport::money([$group->spent]),
            'percent' => (int) round(max($group->spent->micros, 0) * 100 / $highest),
        ], $groups);
    }

    /**
     * Si les appels de la période rangent leur usage par partie, en « partie.usage ».
     *
     * @param list<array{filter: string}> $byPurpose
     */
    private function hasModules(array $byPurpose): bool
    {
        foreach ($byPurpose as $row) {
            if (str_contains($row['filter'], '.')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private function modelNames(): array
    {
        $names = [];

        foreach ($this->store->current()->document['models'] ?? [] as $name => $model) {
            $names[] = \is_array($model) && \is_string($model['model'] ?? null) && '' !== $model['model'] ? $model['model'] : (string) $name;
        }

        return array_values(array_unique($names));
    }

    private static function monthName(\DateTimeImmutable $month): string
    {
        $names = ['janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];

        return $names[(int) $month->format('n') - 1].' '.$month->format('Y');
    }

    private static function permissionOf(string $class): ?string
    {
        $attributes = class_exists($class) ? new \ReflectionClass($class)->getAttributes(ToolPermission::class) : [];

        return [] === $attributes ? null : $attributes[0]->newInstance()->attribute;
    }

    /**
     * Les réglages en vigueur, mis en tableaux, et les choix que le formulaire rapide propose.
     *
     * @return array<string, mixed>
     */
    public function settingsView(): array
    {
        $current = $this->store->current();
        $document = $current->document ?? [];
        /** @var array<string, array<string, mixed>> $models */
        $models = $document['models'] ?? [];
        /** @var array<string, array{model?: string, fallbacks?: list<string>, thinking?: ?string}> $roles */
        $roles = $document['roles'] ?? [];
        /** @var array<string, array{preset?: ?string, model?: ?string, fallbacks?: list<string>, thinking?: ?string, rounds?: ?int, answer?: ?float}> $own */
        $own = $document['purposes'] ?? [];
        /** @var array{daily?: ?float, answer?: ?float, purposes?: array<string, float>, person_hourly?: ?int, mcp_per_minute?: ?int} $ceilings */
        $ceilings = $document['ceilings'] ?? [];
        $currency = \is_string($document['currency'] ?? null) ? $document['currency'] : Currency::Usd->value;
        $needed = array_values(array_unique(array_map(static fn (Purpose $purpose): string => $purpose->role()->value, $this->purposes::cases())));
        $shownRoles = array_values(array_filter(array_map(static fn (Role $role): string => $role->value, Role::cases()), static fn (string $role): bool => isset($roles[$role]) || \in_array($role, $needed, true)));
        /** @var array<string, array{label?: string, model?: string, fallbacks?: list<string>, thinking?: ?string}> $presets */
        $presets = \is_array($document['presets'] ?? null) ? $document['presets'] : [];
        $gaps = null === $current ? [] : FallbackGaps::of($document, $this->purposes);
        $resting = array_column(array_filter($this->restRows(), static fn (array $row): bool => $row['resting']), 'text', 'model');
        $row = static fn (string $name, array $preset, string $label, string $short, bool $own): array => [
            'value' => $name,
            'label' => $label,
            'short' => $short,
            'kind' => $own ? KnownModel::TEXT : self::kindOfRole($name),
            'preset' => $own,
            'model' => $preset['model'] ?? null,
            'fallbacks' => $preset['fallbacks'] ?? [],
            'fallback' => $preset['fallbacks'][0] ?? null,
            'thinking' => $preset['thinking'] ?? null,
            'gaps' => $gaps[$name][$preset['fallbacks'][0] ?? ''] ?? [],
            'resting' => array_values(array_intersect_key($resting, array_flip(array_filter([$preset['model'] ?? null, ...$preset['fallbacks'] ?? []], \is_string(...))))),
        ];

        return [
            'version' => null === $current ? null : self::versionRow($current, $current),
            'currency' => $currency,
            'roles' => [
                ...array_map(static fn (string $role): array => $row($role, $roles[$role] ?? [], self::ROLES[$role], self::SHORT_ROLES[$role], false), $shownRoles),
                ...array_map(static fn (string $name, array $preset): array => $row((string) $name, $preset, (string) ($preset['label'] ?? $name), (string) ($preset['label'] ?? $name), true), array_keys($presets), $presets),
            ],
            'rests' => $this->restRows(),
            'purposes' => array_map(static fn (Purpose $purpose): array => [
                'value' => (string) $purpose->value,
                'role' => self::ROLES[$purpose->role()->value],
                'kind' => self::kindOfPurpose($purpose, $own, $models),
                'stages' => self::stageRows($purpose, $own, $presets),
                'preset' => \is_string($own[(string) $purpose->value]['preset'] ?? null) ? $own[(string) $purpose->value]['preset'] : null,
                'declared_preset' => $purpose instanceof PresetPurpose && null !== $purpose->preset() && isset($presets[$purpose->preset()]) ? (string) ($presets[$purpose->preset()]['label'] ?? $purpose->preset()) : null,
                'model' => $own[(string) $purpose->value]['model'] ?? null,
                'fallbacks' => $own[(string) $purpose->value]['fallbacks'] ?? [],
                'fallback' => $own[(string) $purpose->value]['fallbacks'][0] ?? null,
                'thinking' => $own[(string) $purpose->value]['thinking'] ?? null,
                'rounds' => $own[(string) $purpose->value]['rounds'] ?? null,
                'answer' => $own[(string) $purpose->value]['answer'] ?? null,
                'ceiling' => $ceilings['purposes'][(string) $purpose->value] ?? null,
                'needs' => $purpose instanceof NeedsAbilities ? array_values(array_unique($purpose->needs())) : [],
            ], $this->purposes::cases()),
            'models' => array_map(fn (string $name, array $model): array => $this->modelRow($name, $model), array_keys($models), $models),
            'model_names' => array_keys($models),
            'model_groups' => $this->modelGroups($models),
            'model_labels' => array_map(static fn (string $name, array $model): string => self::modelLabel($name, \is_string($model['model'] ?? null) && '' !== $model['model'] ? $model['model'] : $name), array_keys($models), $models),
            'thinking' => self::THINKING,
            'ability_labels' => KnownModel::ABILITIES,
            'ability_icons' => KnownModel::ABILITY_ICONS,
            'daily' => $ceilings['daily'] ?? null,
            'answer' => $ceilings['answer'] ?? null,
            'person_hourly' => $ceilings['person_hourly'] ?? null,
            'mcp_per_minute' => $ceilings['mcp_per_minute'] ?? null,
            'rounds' => $document['rounds'] ?? Settings::DEFAULT_ROUNDS,
            'rates' => $document['exchange_rates'] ?? [],
            'zone' => 'eu' === ($document['zones']['default'] ?? 'eu') ? 'Europe' : 'partout',
            'features' => array_map(fn (Feature $feature): array => [
                'value' => $feature->value,
                'label' => $feature->label(),
                'description' => $feature->description(),
                'mode' => \is_string($document['features'][$feature->value] ?? null) ? $document['features'][$feature->value] : FeatureMode::On->value,
                'tools' => $this->toolsOfFeature($feature),
            ], $this->features?->offered() ?? Feature::cases()),
            'own_tools' => array_map(fn (string $name): array => [
                'name' => $name,
                'label' => $this->toolLabelOf($name),
                'mode' => 'off' === ($document['tools'][$name] ?? null) ? FeatureMode::Off->value : FeatureMode::On->value,
            ], $this->toolsWithoutFeature()),
            'tool_details' => array_column($this->tools(), null, 'name'),
            'tool_modes' => [FeatureMode::On->value => 'Proposée', FeatureMode::Off->value => 'Désactivée'],
            'modes' => array_combine(
                array_map(static fn (FeatureMode $mode): string => $mode->value, FeatureMode::cases()),
                array_map(static fn (FeatureMode $mode): string => $mode->label(), FeatureMode::cases()),
            ),
            'faults' => $this->editor->faultsOfCurrent(),
            'warnings' => $this->editor->warningsOfCurrent(),
            'taken' => $this->takenView(),
        ];
    }

    /**
     * Ce que chaque limite a pris aujourd'hui : la dépense du jour face à son plafond et à sa
     * réserve, celle de chaque usage qui a son plafond, et chaque geste borné, par personne.
     *
     * @return array{currency: string, spent: float, daily: ?float, reserve: ?float, open: ?float, reserved_for: list<string>, purposes: list<array{name: string, spent: float, ceiling: float}>, gestures: list<array{gesture: string, max: int, window: string, taken: int, people: array<string, int>}>}|null
     */
    private function takenView(): ?array
    {
        $settings = $this->settings();

        if (null === $settings) {
            return null;
        }

        $reference = $settings->exchange->reference;
        $today = $this->today();
        $reserve = $settings->reserve();
        $document = $settings->document;
        $reservedFor = [];

        foreach (\is_array($document['ceilings']['reserve']['purposes'] ?? null) ? $document['ceilings']['reserve']['purposes'] : [] as $value) {
            $reservedFor[] = $this->names->name((string) $value);
        }

        foreach (\is_array($document['ceilings']['reserve']['stages'] ?? null) ? $document['ceilings']['reserve']['stages'] : [] as $value => $stages) {
            foreach (\is_array($stages) ? $stages : [] as $stage) {
                $reservedFor[] = $this->names->stage((string) $value, (string) $stage);
            }
        }

        $purposes = [];

        foreach ($this->purposes::cases() as $purpose) {
            $ceiling = $settings->ceilingFor($purpose);

            if (null !== $ceiling) {
                $purposes[] = ['name' => $this->names->name((string) $purpose->value), 'spent' => $this->log->spentSince($today, $reference, $purpose)->amount(), 'ceiling' => $ceiling->amount()];
            }
        }

        return [
            'currency' => $reference->value,
            'spent' => $this->log->spentSince($today, $reference)->amount(),
            'daily' => $settings->daily?->amount(),
            'reserve' => $reserve?->amount(),
            'open' => null === $reserve || null === $settings->daily ? null : max(0.0, $settings->daily->amount() - $reserve->amount()),
            'reserved_for' => $reservedFor,
            'purposes' => $purposes,
            'gestures' => array_map(static fn (array $row): array => [
                'gesture' => $row['gesture'],
                'max' => $row['max'],
                'window' => null === $row['hours'] ? 'par jour' : \sprintf('en %d heures', $row['hours']),
                'taken' => array_sum($row['taken']),
                'people' => $row['taken'],
            ], $this->quota?->overview() ?? []),
        ];
    }

    /**
     * Le document en vigueur, complété par le formulaire rapide : le modèle et la réflexion de
     * chaque rôle et de chaque usage, les deux plafonds, et le réglage de chaque fonction.
     *
     * @param array<string, mixed> $form
     *
     * @return array<string, mixed>
     */
    public function quickEdit(array $form): array
    {
        $document = $this->store->current()->document ?? [];
        $text = static fn (mixed $value): ?string => \is_string($value) && '' !== trim($value) ? trim($value) : null;
        $amount = static fn (mixed $value): mixed => null === $text($value) ? null : (is_numeric($normalized = str_replace([',', ' '], ['.', ''], (string) $value)) ? (float) $normalized : $value);

        foreach (\is_array($form['roles'] ?? null) ? $form['roles'] : [] as $role => $fields) {
            if (!\is_array($fields) || null === $text($fields['model'] ?? null)) {
                continue;
            }

            /** @var array<string, mixed> $kept */
            $kept = \is_array($document['roles'][$role] ?? null) ? $document['roles'][$role] : [];
            $kept = self::withFallback($kept, $fields, $text($fields['model']), $text);

            $document['roles'][$role] = ['model' => $text($fields['model']), 'thinking' => $text($fields['thinking'] ?? null)] + $kept;
        }

        foreach (\is_array($form['presets'] ?? null) ? $form['presets'] : [] as $preset => $fields) {
            if (!\is_array($fields) || null === $text($fields['model'] ?? null) || !\is_array($document['presets'][$preset] ?? null)) {
                continue;
            }

            /** @var array<string, mixed> $kept */
            $kept = self::withFallback($document['presets'][$preset], $fields, $text($fields['model']), $text);

            $document['presets'][$preset] = ['model' => $text($fields['model']), 'thinking' => $text($fields['thinking'] ?? null)] + $kept;
        }

        foreach (\is_array($form['purposes'] ?? null) ? $form['purposes'] : [] as $purpose => $fields) {
            if (!\is_array($fields)) {
                continue;
            }

            /** @var array<string, mixed> $kept */
            $kept = \is_array($document['purposes'][$purpose] ?? null) ? $document['purposes'][$purpose] : [];
            $model = $text($fields['model'] ?? null);
            $kept = self::withFallback($kept, $fields, $model, $text);

            $own = ['model' => $model, 'thinking' => $text($fields['thinking'] ?? null)] + $kept;

            if (\array_key_exists('preset', $fields)) {
                $own['preset'] = $text($fields['preset']);
            }

            foreach (\is_array($fields['stages'] ?? null) ? $fields['stages'] : [] as $stage => $at) {
                if (!\is_array($at)) {
                    continue;
                }

                /** @var array<string, mixed> $was */
                $was = \is_array($own['stages'][$stage] ?? null) ? $own['stages'][$stage] : [];
                $stageModel = $text($at['model'] ?? null);
                $was = self::withFallback($was, $at, $stageModel, $text);
                $level = $text($at['role'] ?? null);
                $starting = null === $level || null !== Role::tryFrom($level);
                $entry = ['role' => $starting ? $level : null, 'preset' => $starting ? null : $level, 'model' => $stageModel, 'thinking' => $text($at['thinking'] ?? null)] + $was;

                if (null === $entry['role'] && null === $entry['preset'] && null === $entry['model'] && null === $entry['thinking'] && [] === ($entry['fallbacks'] ?? [])) {
                    unset($own['stages'][$stage]);
                } else {
                    $own['stages'][$stage] = $entry;
                }
            }

            if ([] === ($own['stages'] ?? null)) {
                unset($own['stages']);
            }

            if (null === $own['model'] && null === ($own['preset'] ?? null) && null === $own['thinking'] && null === ($own['rounds'] ?? null) && null === ($own['answer'] ?? null) && [] === ($own['fallbacks'] ?? []) && !isset($own['stages'])) {
                unset($document['purposes'][$purpose]);
            } else {
                $document['purposes'][$purpose] = $own;
            }
        }

        if (\array_key_exists('daily', $form)) {
            $document['ceilings']['daily'] = $amount($form['daily']);
        }

        if (\array_key_exists('answer', $form)) {
            $document['ceilings']['answer'] = $amount($form['answer']);
        }

        foreach (['person_hourly', 'mcp_per_minute'] as $brake) {
            if (\array_key_exists($brake, $form)) {
                $document['ceilings'][$brake] = null === $text($form[$brake]) ? null : (ctype_digit((string) $text($form[$brake])) ? (int) $text($form[$brake]) : $form[$brake]);
            }
        }

        $add = \is_array($form['add_model'] ?? null) ? $form['add_model'] : [];
        $known = null === $text($add['id'] ?? null) ? null : KnownModels::find((string) $text($add['id']));
        $platform = $text($add['platform'] ?? null);

        if (null !== $known && null === $platform) {
            foreach (\is_array($document['models'] ?? null) ? $document['models'] : [] as $model) {
                if (\is_array($model) && ($model['family'] ?? null) === $known->family && \is_string($model['platform'] ?? null)) {
                    $platform = $model['platform'];
                    break;
                }
            }
        }

        if (null !== $known && null !== $platform) {
            $alias = $text($add['alias'] ?? null) ?? $known->id;

            if (!isset($document['models'][$alias])) {
                $document['models'][$alias] = $known->entry($platform);
            }
        }

        foreach (\is_array($form['features'] ?? null) ? $form['features'] : [] as $feature => $mode) {
            if (null !== Feature::tryFrom((string) $feature) && \is_string($mode)) {
                $document['features'][$feature] = $mode;
            }
        }

        $own = $this->toolsWithoutFeature();

        foreach (\is_array($form['tools'] ?? null) ? $form['tools'] : [] as $tool => $mode) {
            if (\in_array((string) $tool, $own, true) && \is_string($mode)) {
                $document['tools'][(string) $tool] = $mode;
            }
        }

        return $document;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function versions(): array
    {
        $current = $this->store->current();

        return array_map(static fn (SettingsVersion $version): array => self::versionRow($version, $current), $this->store->history(100));
    }

    public function version(string $id): ?SettingsVersion
    {
        foreach ($this->store->history(500) as $version) {
            if ($version->id === $id) {
                return $version;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function currentDocument(): ?array
    {
        return $this->store->current()?->document;
    }

    /**
     * La version en vigueur, telle que les pages la montrent.
     *
     * @return array<string, mixed>|null
     */
    public function currentVersion(): ?array
    {
        $current = $this->store->current();

        return null === $current ? null : self::versionRow($current, $current);
    }

    public function isCurrent(SettingsVersion $version): bool
    {
        return $this->store->current()?->id === $version->id;
    }

    /**
     * @return array<string, mixed>
     */
    public static function versionRow(SettingsVersion $version, ?SettingsVersion $current): array
    {
        return [
            'id' => $version->id,
            'saved_at' => $version->savedAt->format('d/m/Y à H:i'),
            'author' => $version->author,
            'note' => $version->note,
            'current' => $current?->id === $version->id,
        ];
    }

    /**
     * Ce qui change dans les réglages en passant de l'un à l'autre, réglage par réglage, avec la
     * valeur d'avant et celle d'après (nulle quand le réglage n'existe pas d'un côté).
     *
     * @param array<string, mixed> $from
     * @param array<string, mixed> $to
     *
     * @return list<array{path: string, before: ?string, after: ?string}>
     */
    public static function changes(array $from, array $to): array
    {
        $before = self::flatten($from);
        $after = self::flatten($to);
        $changes = [];

        foreach (array_unique([...array_keys($before), ...array_keys($after)]) as $path) {
            if (($before[$path] ?? null) !== ($after[$path] ?? null)) {
                $changes[] = ['path' => (string) $path, 'before' => $before[$path] ?? null, 'after' => $after[$path] ?? null];
            }
        }

        usort($changes, static fn (array $a, array $b): int => $a['path'] <=> $b['path']);

        return $changes;
    }

    /**
     * @param array<array-key, mixed> $document
     *
     * @return array<string, string>
     */
    private static function flatten(array $document, string $prefix = ''): array
    {
        $flat = [];

        foreach ($document as $key => $value) {
            $path = '' === $prefix ? (string) $key : $prefix.' › '.$key;

            if (\is_array($value) && [] !== $value) {
                $flat += self::flatten($value, $path);
            } else {
                $flat[$path] = json_encode($value, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_PRESERVE_ZERO_FRACTION) ?: '…';
            }
        }

        return $flat;
    }

    /**
     * Un modèle tel qu'une liste le propose : son vrai nom chez le fournisseur, puis le nom que lui
     * donnent les réglages quand il diffère.
     */
    private static function modelLabel(string $name, string $id): string
    {
        return $id !== $name ? $id.' ('.$name.')' : $name;
    }

    /**
     * Le nom qu'une personne lit pour un outil : celui qu'il se donne, ou son nom technique rendu
     * lisible.
     */
    private static function toolLabel(Tool $tool): string
    {
        $class = $tool->getReference()->getClass();

        return is_subclass_of($class, Labeled::class) ? $class::label() : ucfirst(str_replace(['_', '-'], ' ', $tool->getName()));
    }

    private function toolLabelOf(string $name): string
    {
        foreach ($this->toolbox?->getTools() ?? [] as $tool) {
            if ($tool->getName() === $name) {
                return self::toolLabel($tool);
            }
        }

        return ucfirst(str_replace(['_', '-'], ' ', $name));
    }

    /**
     * @param array<string, mixed> $document
     */
    public static function json(array $document): string
    {
        return json_encode($document, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_PRESERVE_ZERO_FRACTION | \JSON_THROW_ON_ERROR);
    }

    /**
     * @return list<string>
     */
    public function usedModels(): array
    {
        return $this->settings()?->usedModels() ?? [];
    }

    private function today(): \DateTimeImmutable
    {
        return $this->clock->now()->setTime(0, 0);
    }

    private function settings(): ?Settings
    {
        return $this->store->current()?->settings();
    }

    /**
     * Ce que garde un niveau ou une tâche quand on enregistre son modèle de secours : celui du
     * formulaire, ou rien. Sans choix de secours dans le formulaire, changer le modèle efface le
     * secours, qui n'irait plus avec lui. Le formulaire ne montre que le premier secours : s'il n'a
     * pas bougé, la liste entière reste.
     *
     * @param array<string, mixed>     $kept
     * @param array<array-key, mixed>  $fields
     * @param \Closure(mixed): ?string $text
     *
     * @return array<string, mixed>
     */
    private static function withFallback(array $kept, array $fields, ?string $model, \Closure $text): array
    {
        if (!\array_key_exists('fallback', $fields)) {
            if (($kept['model'] ?? null) !== $model) {
                unset($kept['fallbacks']);
            }

            return $kept;
        }

        $fallback = $text($fields['fallback']);
        $existing = \is_array($kept['fallbacks'] ?? null) ? $kept['fallbacks'] : [];

        if (null === $fallback || $fallback === $model) {
            unset($kept['fallbacks']);
        } elseif (($existing[0] ?? null) !== $fallback) {
            $kept['fallbacks'] = [$fallback];
        }

        return $kept;
    }

    /**
     * Ce que produit le modèle d'une tâche : ce que demande son niveau, sauf quand elle nomme un
     * modèle connu qui produit autre chose qu'un texte — une voix, des empreintes —, qui dit alors
     * ce qu'elle est.
     *
     * @param array<array-key, mixed>             $own
     * @param array<string, array<string, mixed>> $models
     */
    private static function kindOfPurpose(Purpose $purpose, array $own, array $models): string
    {
        $kind = self::kindOfRole($purpose->role()->value);
        $name = \is_array($own[(string) $purpose->value] ?? null) ? ($own[(string) $purpose->value]['model'] ?? null) : null;

        if (KnownModel::TEXT !== $kind || !\is_string($name) || '' === $name) {
            return $kind;
        }

        $id = \is_string($models[$name]['model'] ?? null) && '' !== $models[$name]['model'] ? $models[$name]['model'] : $name;

        return KnownModels::find($id)->kind ?? $kind;
    }

    /**
     * Les étages d'une tâche, avec ce que l'application déclare pour chacun et ce que les réglages
     * en changent.
     *
     * @param array<array-key, mixed> $own
     * @param array<array-key, mixed> $presets
     *
     * @return list<array{name: string, title: string, declared_preset: string, declared_thinking: ?string, role: ?string, model: ?string, thinking: ?string, fallbacks: list<string>}>
     */
    private static function stageRows(Purpose $purpose, array $own, array $presets = []): array
    {
        $rows = [];
        $set = \is_array($own[(string) $purpose->value] ?? null) && \is_array($own[(string) $purpose->value]['stages'] ?? null) ? $own[(string) $purpose->value]['stages'] : [];

        foreach (Stage::of($purpose) as $stage) {
            $mine = \is_array($set[$stage->name] ?? null) ? $set[$stage->name] : [];
            $text = static fn (string $key): ?string => \is_string($mine[$key] ?? null) && '' !== $mine[$key] ? $mine[$key] : null;

            $rows[] = [
                'name' => $stage->name,
                'title' => $stage->title(),
                'declared_preset' => match (true) {
                    null !== $stage->preset && isset($presets[$stage->preset]) => 'préréglage '.(\is_array($presets[$stage->preset]) && \is_string($presets[$stage->preset]['label'] ?? null) ? $presets[$stage->preset]['label'] : $stage->preset),
                    null === $stage->role => 'le préréglage de la tâche',
                    default => 'préréglage '.self::SHORT_ROLES[$stage->role->value],
                },
                'declared_thinking' => null === $stage->thinking ? null : self::THINKING[$stage->thinking->value],
                'role' => $text('preset') ?? $text('role'),
                'model' => $text('model'),
                'thinking' => $text('thinking'),
                'fallbacks' => array_values(array_filter(\is_array($mine['fallbacks'] ?? null) ? $mine['fallbacks'] : [], \is_string(...))),
            ];
        }

        return $rows;
    }

    private static function kindOfRole(string $role): string
    {
        return match ($role) {
            Role::Image->value => KnownModel::IMAGE,
            Role::Voice->value => KnownModel::VOICE,
            Role::Embedding->value => KnownModel::EMBEDDING,
            default => KnownModel::TEXT,
        };
    }

    private const array MAKERS = ['claude' => 'Anthropic', 'gemini' => 'Google', 'openai' => 'Modèles ouverts'];

    /**
     * Les modèles des réglages, pour chaque sorte de modèle, rangés par fournisseur : un niveau ne
     * propose que les modèles qui produisent ce qu'il demande, et ceux dont on ne sait rien — sauf
     * pour les empreintes, que seul un modèle d'empreintes du catalogue rend.
     *
     * @param array<string, array<string, mixed>> $models
     *
     * @return array<string, array<string, list<array{name: string, label: string, abilities: list<string>}>>>
     */
    private function modelGroups(array $models): array
    {
        $groups = [KnownModel::TEXT => [], KnownModel::IMAGE => [], KnownModel::VOICE => [], KnownModel::EMBEDDING => []];

        foreach ($models as $name => $model) {
            $id = \is_string($model['model'] ?? null) && '' !== $model['model'] ? $model['model'] : (string) $name;
            $maker = self::MAKERS[\is_string($model['family'] ?? null) ? $model['family'] : ''] ?? 'Autres';
            $known = KnownModels::find($id);
            $kind = $known?->kind;
            $entry = ['name' => (string) $name, 'label' => self::modelLabel((string) $name, $id), 'abilities' => $known->abilities ?? []];

            foreach (array_keys($groups) as $each) {
                if ($kind === $each || (null === $kind && KnownModel::EMBEDDING !== $each)) {
                    $groups[$each][$maker][] = $entry;
                }
            }
        }

        return array_map(static function (array $byMaker): array {
            ksort($byMaker);

            return $byMaker;
        }, $groups);
    }

    /**
     * La liste de tous les modèles des fournisseurs branchés : ceux des réglages, activés, et ceux que
     * le paquet connaît pour une famille déjà branchée, à activer. Filtrée et triée comme demandé.
     *
     * @param array<string, string|list<string>> $filters q, fournisseur, type, etat, sait, tri, sens
     *
     * @return array<string, mixed>
     */
    public function catalogView(array $filters): array
    {
        $document = $this->store->current()->document ?? [];
        /** @var array<string, array<string, mixed>> $models */
        $models = $document['models'] ?? [];
        $references = $this->references($document);
        $platforms = [];
        $rows = [];

        foreach ($models as $alias => $model) {
            $alias = (string) $alias;
            $id = \is_string($model['model'] ?? null) && '' !== $model['model'] ? $model['model'] : $alias;
            $known = KnownModels::find($id);
            $row = $this->modelRow($alias, $model);
            $family = \is_string($model['family'] ?? null) ? $model['family'] : '';

            if (\is_string($model['platform'] ?? null)) {
                $platforms[$family] ??= $model['platform'];
            }

            $rows[] = [
                'id' => $id,
                'alias' => $alias,
                'label' => $known->label ?? $id,
                'maker' => self::MAKERS[$family] ?? 'Autres',
                'kind' => $known?->kind,
                'abilities' => $known?->abilityLabels() ?? [],
                'context' => $known?->context,
                'input' => $row['price']['input'] ?? null,
                'output' => $row['price']['output'] ?? null,
                'currency' => $row['price']['currency'] ?? null,
                'platform' => $row['platform'],
                'platform_label' => $row['platform_label'],
                'region' => $row['region'],
                'retires' => $row['retires'],
                'retired' => $row['retired'],
                'note' => $known?->note,
                'active' => true,
                'used_by' => $references[$alias] ?? [],
                'can' => true,
            ];
        }

        foreach (KnownModels::all() as $known) {
            $configured = array_filter($rows, static fn (array $row): bool => $row['id'] === $known->id);
            $platform = $platforms[$known->family] ?? null;

            if ([] !== $configured || null === $platform) {
                continue;
            }

            $rows[] = [
                'id' => $known->id,
                'alias' => null,
                'label' => $known->label,
                'maker' => self::MAKERS[$known->family],
                'kind' => $known->kind,
                'abilities' => $known->abilityLabels(),
                'context' => $known->context,
                'input' => $known->prices[0]['input'],
                'output' => $known->prices[0]['output'],
                'currency' => 'USD',
                'platform' => $platform,
                'platform_label' => self::platformLabel($platform),
                'region' => 'global',
                'retires' => null === $known->retires ? null : new \DateTimeImmutable($known->retires)->format('d/m/Y'),
                'retired' => null !== $known->retires && $known->retires <= $this->today()->format('Y-m-d'),
                'note' => $known->note,
                'active' => false,
                'used_by' => [],
                'can' => true,
            ];
        }

        $makers = array_values(array_unique(array_column($rows, 'maker')));
        sort($makers);
        $kinds = array_values(array_unique(array_filter(array_column($rows, 'kind'))));
        $total = \count($rows);
        $text = static fn (string $key): string => \is_string($filters[$key] ?? null) ? $filters[$key] : '';
        $search = mb_strtolower(trim($text('q')));
        $maker = $text('fournisseur');
        $kind = $text('type');
        $state = $text('etat');
        $abilities = \is_array($filters['sait'] ?? null) ? array_values(array_filter($filters['sait'], static fn (string $each): bool => \array_key_exists($each, KnownModel::ABILITIES))) : [];
        $rows = array_values(array_filter($rows, static fn (array $row): bool => ('' === $search || str_contains(mb_strtolower($row['id'].' '.$row['label'].' '.($row['alias'] ?? '')), $search))
            && ('' === $maker || $row['maker'] === $maker)
            && ('' === $kind || $row['kind'] === $kind)
            && [] === array_diff($abilities, array_keys($row['abilities']))
            && match ($state) {
                'active' => $row['active'],
                'available' => !$row['active'],
                'used' => [] !== $row['used_by'],
                default => true,
            }));

        $sort = \array_key_exists($text('tri'), self::CATALOG_SORTS) ? $text('tri') : '';
        $descending = 'desc' === $text('sens');
        usort($rows, static function (array $a, array $b) use ($sort, $descending): int {
            if ('' !== $sort) {
                $first = $a[self::CATALOG_SORTS[$sort]] ?? null;
                $second = $b[self::CATALOG_SORTS[$sort]] ?? null;

                if (null === $first xor null === $second) {
                    return null === $first ? 1 : -1;
                }
            }

            $order = '' === $sort
                ? [$b['active'] <=> $a['active'], $a['maker'] <=> $b['maker'], $a['label'] <=> $b['label']]
                : [$a[self::CATALOG_SORTS[$sort]] <=> $b[self::CATALOG_SORTS[$sort]] ?: $a['label'] <=> $b['label']];

            foreach ($order as $each) {
                if (0 !== $each) {
                    return $descending ? -$each : $each;
                }
            }

            return 0;
        });

        return [
            'rows' => $rows,
            'total' => $total,
            'makers' => $makers,
            'kinds' => array_map(static fn (string $key): array => ['value' => $key, 'label' => self::KINDS[$key]], $kinds),
            'filter' => ['q' => $text('q'), 'fournisseur' => $maker, 'type' => $kind, 'etat' => $state, 'sait' => $abilities],
            'sort' => $sort,
            'direction' => $descending ? 'desc' : 'asc',
            'kind_labels' => self::KINDS,
            'ability_labels' => KnownModel::ABILITIES,
            'ability_icons' => KnownModel::ABILITY_ICONS,
            'version' => ($current = $this->store->current()) ? self::versionRow($current, $current) : null,
        ];
    }

    /**
     * Les réglages avec ce modèle activé ou retiré. Un modèle encore choisi quelque part ne se
     * retire pas : la liste de ce qui l'emploie remonte à la place.
     *
     * @return array{0: array<string, mixed>, 1: list<string>}
     */
    public function toggleModel(string $id, bool $enable): array
    {
        $document = $this->store->current()->document ?? [];
        /** @var array<string, array<string, mixed>> $models */
        $models = $document['models'] ?? [];
        $alias = null;

        foreach ($models as $name => $model) {
            if ((\is_string($model['model'] ?? null) && '' !== $model['model'] ? $model['model'] : (string) $name) === $id) {
                $alias = (string) $name;
                break;
            }
        }

        if ($enable) {
            $known = KnownModels::find($id);

            if (null === $alias && null !== $known) {
                $platform = null;

                foreach ($models as $model) {
                    if (($model['family'] ?? null) === $known->family && \is_string($model['platform'] ?? null)) {
                        $platform = $model['platform'];
                        break;
                    }
                }

                if (null !== $platform) {
                    $document['models'][$known->id] = $known->entry($platform);
                }
            }

            return [$document, []];
        }

        if (null === $alias) {
            return [$document, []];
        }

        $by = $this->references($document)[$alias] ?? [];

        if ([] !== $by) {
            return [$document, $by];
        }

        unset($document['models'][$alias]);

        return [$document, []];
    }

    /**
     * Ce qui emploie chaque modèle des réglages : un niveau, un type ou une tâche, comme modèle
     * ou comme modèle de secours.
     *
     * @param array<string, mixed> $document
     *
     * @return array<string, list<string>>
     */
    private function references(array $document): array
    {
        $by = [];
        $note = static function (mixed $entry, string $where) use (&$by): void {
            if (!\is_array($entry)) {
                return;
            }

            foreach ([$entry['model'] ?? null, ...(\is_array($entry['fallbacks'] ?? null) ? $entry['fallbacks'] : [])] as $name) {
                if (\is_string($name) && !\in_array($where, $by[$name] ?? [], true)) {
                    $by[$name][] = $where;
                }
            }
        };

        foreach (\is_array($document['roles'] ?? null) ? $document['roles'] : [] as $role => $entry) {
            $note($entry, self::ROLES[$role] ?? (string) $role);
        }

        foreach (\is_array($document['purposes'] ?? null) ? $document['purposes'] : [] as $purpose => $entry) {
            $note($entry, 'tâche '.$this->names->name((string) $purpose));
        }

        return $by;
    }

    /** Les colonnes que le catalogue sait trier, et la valeur qu'elles comparent. */
    private const array CATALOG_SORTS = ['nom' => 'label', 'fournisseur' => 'maker', 'type' => 'kind', 'envoi' => 'input', 'reponse' => 'output', 'contexte' => 'context', 'etat' => 'active'];

    private const array KINDS = [KnownModel::TEXT => 'texte', KnownModel::IMAGE => 'image', KnownModel::VOICE => 'voix', KnownModel::EMBEDDING => 'empreintes'];

    /**
     * Le fournisseur tel qu'une personne le nomme, à partir de l'identifiant du service qui le sert.
     */
    public static function platformLabel(string $platform): string
    {
        return match (true) {
            str_contains($platform, 'vertex') => 'Google Vertex AI',
            str_contains($platform, 'anthropic') => 'Anthropic',
            str_contains($platform, 'gemini') => 'Google Gemini',
            default => $platform,
        };
    }

    /**
     * @param array<string, mixed> $model
     *
     * @return array<string, mixed>
     */
    private function modelRow(string $name, array $model): array
    {
        $today = $this->today()->format('Y-m-d');
        /** @var list<array{since: string, currency: string, input: float, cache_read?: float, output: float, search?: float}> $prices */
        $prices = \is_array($model['prices'] ?? null) ? $model['prices'] : [];
        $valid = array_values(array_filter($prices, static fn (array $price): bool => $price['since'] <= $today));
        usort($valid, static fn (array $a, array $b): int => $b['since'] <=> $a['since']);
        $price = $valid[0] ?? null;
        $retires = \is_string($model['retires'] ?? null) ? $model['retires'] : null;

        return [
            'name' => $name,
            'provider' => \is_string($model['model'] ?? null) && '' !== $model['model'] ? $model['model'] : null,
            'platform' => $model['platform'] ?? '',
            'platform_label' => \is_string($model['platform'] ?? null) ? self::platformLabel($model['platform']) : '',
            'kind' => null === ($known = KnownModels::find(\is_string($model['model'] ?? null) && '' !== $model['model'] ? $model['model'] : $name)) ? null : self::KINDS[$known->kind],
            'abilities' => $known?->abilityLabels() ?? [],
            'family' => $model['family'] ?? '',
            'region' => $model['region'] ?? null,
            'retires' => null === $retires ? null : new \DateTimeImmutable($retires)->format('d/m/Y'),
            'retired' => null !== $retires && $retires <= $today,
            'price' => null === $price ? null : [
                'currency' => $price['currency'],
                'input' => $price['input'],
                'cache_read' => $price['cache_read'] ?? 0.0,
                'output' => $price['output'],
                'search' => $price['search'] ?? 0.0,
                'since' => new \DateTimeImmutable($price['since'])->format('d/m/Y'),
            ],
            'used' => \in_array($name, $this->usedModels(), true),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function callRow(CallRecord $record): array
    {
        [$label, $tone] = self::OUTCOMES[$record->outcome->value];

        return [
            'id' => $record->id,
            'at' => $record->startedAt->format('d/m/Y H:i:s'),
            'day' => $record->startedAt->format('d/m'),
            'time' => $record->startedAt->format('H:i:s'),
            'answered' => Outcome::Answered === $record->outcome,
            'purpose' => $record->purpose,
            'stage' => $record->stage,
            'model' => $record->model,
            'region' => $record->region,
            'duration' => DailyReport::seconds($record->durationMs),
            'input' => $record->inputTokens + $record->cacheReadTokens + $record->cacheWriteTokens,
            'output' => $record->outputTokens + $record->thinkingTokens,
            'spent' => DailyReport::money([$record->referenceCost()]),
            'outcome' => $label,
            'tone' => $tone,
            'error' => $record->error,
            'reason' => Outcome::Answered === $record->outcome ? null : self::reason($record->error ?? $record->outcome->value)['reason'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    /**
     * La version des réglages qui servait à ce moment : la dernière enregistrée avant lui, puisque
     * des réglages enregistrés valent dès l'appel suivant et qu'une version ne se réécrit jamais.
     *
     * @return array{id: string, at: string, author: string, note: ?string, current: bool}|null
     */
    private function servedAt(\DateTimeImmutable $moment): ?array
    {
        $history = $this->store->history(500);

        foreach ($history as $version) {
            if ($version->savedAt <= $moment) {
                return [
                    'id' => $version->id,
                    'at' => $version->savedAt->format('d/m/Y H:i'),
                    'author' => $version->author,
                    'note' => $version->note,
                    'current' => $version->id === $history[0]->id,
                ];
            }
        }

        return null;
    }

    /**
     * Efface toutes les traces écrites jusqu'ici.
     *
     * @return int combien ont été effacées
     */
    public function eraseTraces(): int
    {
        return $this->traces?->purge($this->clock->now()->modify('+1 second')) ?? 0;
    }

    /**
     * Où chaque outil est proposé, quand l'application place ses outils : un tableau des outils
     * par endroit, ou nul.
     *
     * @return array{places: list<string>, rows: list<array{tool: string, label: string, in: list<bool>}>}|null
     */
    public function placements(): ?array
    {
        if (!$this->places->declared() || null === $this->toolbox) {
            return null;
        }

        $places = $this->places->places();
        $names = array_map(static fn (Tool $tool): string => $tool->getName(), $this->toolbox->getTools());
        sort($names);

        return [
            'places' => $places,
            'rows' => array_map(fn (string $tool): array => [
                'tool' => $tool,
                'label' => $this->toolLabelOf($tool),
                'in' => array_map(fn (string $place): bool => $this->places->offers($tool, $place), $places),
            ], $names),
        ];
    }

    /**
     * Les derniers appels reçus par le serveur MCP, du plus récent au plus ancien.
     *
     * @return list<array<string, mixed>>
     */
    public function mcpCalls(int $limit = 30): array
    {
        return array_map(static fn (McpCall $call): array => [
            'at' => $call->calledAt->format('d/m/Y H:i'),
            'tool' => $call->tool,
            'account' => $call->account,
            'parameters' => implode(', ', $call->parameters),
            'duration' => $call->durationMs < 1000 ? $call->durationMs.' ms' : number_format($call->durationMs / 1000, 1, ',', ' ').' s',
            'outcome' => match ($call->outcome) {
                McpCall::DONE => ['fait', 'success'],
                McpCall::REFUSED => ['refusé : droit manquant', 'warning'],
                default => ['échoué', 'danger'],
            },
        ], $this->mcpCalls?->latest($limit) ?? []);
    }

    /**
     * @return array<string, mixed>
     */
    private static function missingRow(MissingReport $report): array
    {
        return [
            'at' => $report->reportedAt->format('d/m/Y H:i'),
            'text' => $report->text,
            'purpose' => $report->purpose,
        ];
    }
}
