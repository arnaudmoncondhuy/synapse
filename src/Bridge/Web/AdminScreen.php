<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Web;

use ArnaudMoncondhuy\Synapse\Agent\ContextArguments;
use ArnaudMoncondhuy\Synapse\Agent\Gesture;
use ArnaudMoncondhuy\Synapse\Agent\Labeled;
use ArnaudMoncondhuy\Synapse\Agent\NeedsFeature;
use ArnaudMoncondhuy\Synapse\Agent\RemoteTool;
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
use ArnaudMoncondhuy\Synapse\Editing\MissingSettings;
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
use ArnaudMoncondhuy\Synapse\Protections;
use ArnaudMoncondhuy\Synapse\ProviderFailure;
use ArnaudMoncondhuy\Synapse\Purpose;
use ArnaudMoncondhuy\Synapse\PurposeNames;
use ArnaudMoncondhuy\Synapse\QuotaRetry;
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

    /** Ce que la liste des appels retient quand elle montre tous ceux qui n'ont pas abouti. */
    public const string UNSUCCESSFUL = 'unsuccessful';

    /** Pour chaque issue, son nom et le ton qui la signale. */
    public const array OUTCOMES = [
        'answered' => ['réussi', 'success'],
        'interrupted' => ['interrompu', 'warning'],
        'unreadable' => ['illisible', 'warning'],
        'failed' => ['échoué', 'danger'],
        'refused' => ['refusé : limite de dépense atteinte', 'warning'],
    ];

    /**
     * @param class-string<Purpose>      $purposes
     * @param array<string, string>      $toolPermissions le droit d'un outil, par son nom, quand sa classe ne le déclare pas
     * @param iterable<ToolboxInterface> $mcpToolboxes    les boîtes que l'application ne sert qu'à son serveur MCP
     * @param int|null                   $traceDays       combien de jours une trace se montre ; nul, tant qu'elle est là
     * @param list<string>               $platforms       les plateformes que l'application a branchées
     * @param array<string, string>      $platformLabels  le nom de fournisseur que l'application donne à une plateforme, par son identifiant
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
        private ?LimitCards $limits = null,
        private iterable $mcpToolboxes = [],
        private ?int $traceDays = null,
        private array $platforms = [],
        private ?Protections $protections = null,
        private array $platformLabels = [],
    ) {
    }

    /**
     * L'auteur d'une version tel qu'il se lit après « par » : le compte, ou d'où elle vient quand
     * aucun compte ne l'a enregistrée.
     */
    public static function authorLabel(string $author): string
    {
        if (AdminController::ANONYMOUS === $author) {
            return 'une personne non connectée';
        }

        if (!str_starts_with($author, MissingSettings::IMPORT_AUTHOR)) {
            return $author;
        }

        $who = trim(substr($author, \strlen(MissingSettings::IMPORT_AUTHOR)));

        return '' === $who ? 'la console' : \sprintf('la console (%s)', $who);
    }

    /**
     * Où un modèle est servi, en mots ; une région précise garde le nom que lui donne le fournisseur.
     */
    public static function regionLabel(?string $region): ?string
    {
        return match ($region) {
            'global' => 'monde entier',
            'eu' => 'Europe',
            default => $region,
        };
    }

    /**
     * Un prix ou une limite tel qu'il est écrit dans les réglages : deux décimales, et davantage
     * seulement quand il en a.
     */
    public static function price(float $amount, string $currency): string
    {
        [$units, $decimals] = explode(',', number_format($amount, 6, ',', ' '));

        return $units.','.str_pad(rtrim($decimals, '0'), 2, '0').' '.$currency;
    }

    /**
     * Ce qu'un appel a coûté ; un tiret quand il n'a pas abouti et ne se paie pas.
     */
    private static function costOf(CallRecord $record, Money $cost, ?int $decimals = null): string
    {
        return 0 === $cost->micros && Outcome::Answered !== $record->outcome ? '—' : DailyReport::money([$cost], $decimals);
    }

    /**
     * La vue d'ensemble : ce qui demande d'agir (des réglages faux, un modèle mis de côté, une tâche
     * en panne), la dépense du jour face à son plafond, et ce qui a manqué au modèle.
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
        $failing = [];

        foreach (DailyReport::byDay($this->log->tally($week)) as $rows) {
            foreach ($rows as $row) {
                $known = $failing[$row['purpose']] ?? ['value' => $row['purpose'], 'calls' => 0, 'failed' => 0, 'retried' => 0];
                // Un essai redemandé après l'attente d'un quota n'est pas une demande qui échoue.
                $retried = $row['reasons'][QuotaRetry::RETRIED] ?? 0;
                $failing[$row['purpose']] = ['value' => $row['purpose'], 'calls' => $known['calls'] + $row['calls'] - $retried, 'failed' => $known['failed'] + $row['failed'] - $retried, 'retried' => $known['retried'] + $retried];
            }
        }

        $failing = array_filter($failing, static fn (array $purpose): bool => self::failing($purpose['calls'], $purpose['failed']));
        $order = array_flip(array_map(static fn (Purpose $purpose): string => (string) $purpose->value, $this->purposes::cases()));
        $failing = array_intersect_key($failing, $order);
        uksort($failing, static fn (string $one, string $other): int => $order[$one] <=> $order[$other]);

        return [
            'today' => [
                'spent' => DailyReport::money([$spentToday]),
                'ceiling' => null === $daily ? null : DailyReport::money([$daily]),
                'percent' => null === $daily || 0 === $daily->micros ? null : min(100, (int) round($spentToday->micros * 100 / $daily->micros)),
                'calls' => $calls,
                'failed' => $calls - $answered,
            ],
            'week' => DailyReport::money([$this->log->spentSince($week, $reference)]),
            'failing' => array_values($failing),
            'failing_period' => self::period($week, $today->modify('+1 day')),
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
     * Une période telle que l'adresse de la liste des appels la porte : le premier moment compris,
     * une barre, puis le premier moment laissé de côté, ou rien quand elle court encore.
     */
    public static function period(\DateTimeImmutable $since, ?\DateTimeImmutable $until = null): string
    {
        return $since->format('Y-m-d\TH:i').'/'.($until?->format('Y-m-d\TH:i') ?? '');
    }

    /**
     * Une date qu'une adresse porte ; rien quand elle ne se lit pas.
     */
    public static function readDate(string $format, string $date): ?\DateTimeImmutable
    {
        return str_contains($date, "\0") ? null : (\DateTimeImmutable::createFromFormat($format, $date) ?: null);
    }

    /**
     * La période qu'une adresse porte, et la façon de la dire ; rien quand elle ne se lit pas.
     *
     * @return array{since: \DateTimeImmutable, until: ?\DateTimeImmutable, text: string}|null
     */
    public static function readPeriod(string $period): ?array
    {
        $bounds = explode('/', $period);
        $since = self::readDate('!Y-m-d\TH:i', $bounds[0]);
        $until = self::readDate('!Y-m-d\TH:i', $bounds[1] ?? '');

        if (null === $since || (null !== $until && $until <= $since) || self::period($since, $until) !== $period) {
            return null;
        }

        $whole = '00:00' === $since->format('H:i') && (null === $until || '00:00' === $until->format('H:i'));
        $format = $whole ? 'd/m/Y' : 'd/m/Y H:i';
        $last = $whole ? $until?->modify('-1 day') : $until;

        return ['since' => $since, 'until' => $until, 'text' => null === $last ? 'depuis le '.$since->format($format) : \sprintf('du %s au %s', $since->format($format), $last->format($format))];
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
            'outcomes' => array_map(static fn (array $outcome): string => $outcome[0], self::OUTCOMES) + [self::UNSUCCESSFUL => 'non abouti (tous)'],
            'tracing' => $this->tracing,
        ];
    }

    /** Combien d'appels récents la vue par réponse regroupe au plus. */
    public const int RUN_WINDOW = 1000;

    /**
     * Les réponses que la recherche retient, la plus récente d'abord : chacune avec ses appels
     * comptés, leur durée et leur coût additionnés. La recherche choisit les réponses, et
     * chacune se montre quand même avec tous ses appels. Seuls les appels d'une réponse (ceux qui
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
        $shown = \array_slice($runs, ($page - 1) * self::PAGE, self::PAGE, true);

        if ($query != new CallQuery(run: $query->run)) {
            $shown = array_map(fn (array $calls): array => $this->log->search(new CallQuery(run: $calls[0]->run), self::RUN_WINDOW), $shown);
        }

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
                    'spent' => 1 === \count($calls) ? self::costOf($first, $first->referenceCost()) : DailyReport::money(DailyReport::total(array_map(static fn (CallRecord $call): Money => $call->referenceCost(), $calls))),
                ];
            }, $shown)),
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
                'invoice' => self::costOf($record, $record->cost(), 6),
                'reference' => DailyReport::money([$record->referenceCost()], 6),
                'converted' => $record->cost()->currency !== $record->referenceCost()->currency,
                'account' => $record->account,
                'subject' => $record->subject,
                'run' => $record->run,
            ],
            'run' => array_map(self::callRow(...), $run),
            'served' => $this->servedAt($record->startedAt),
            'trace' => $trace = $this->traceOf($record->id),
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
            'failed' => $this->log->count(new CallQuery($filter->purpose, null, $since, $until, null, $filter->model, $filter->account, unsuccessful: true)),
            'period' => self::period($since, $until),
            'ceiling' => null === $daily ? null : DailyReport::money([$daily]),
            'line' => null === $lineValue ? null : round($lineValue * 100 / $highest, 1),
            'hourly' => $hourly,
            'steps' => $steps,
            'scale' => \count($total) > 1 ? [] : self::scale($highest, $measure, ($single->currency ?? Currency::Usd)->value),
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
     * L'échelle du graphique des dépenses : trois repères au plus, à des valeurs rondes, sous la
     * plus haute.
     *
     * @return list<array{percent: float, label: string}>
     */
    private static function scale(int $highest, string $measure, string $currency): array
    {
        $magnitude = 10 ** (int) floor(log10($highest / 3));
        $step = 10 * $magnitude;

        foreach ([1, 2, 5] as $factor) {
            if ($factor * $magnitude >= $highest / 3) {
                $step = $factor * $magnitude;

                break;
            }
        }

        $step = max(1, (int) round($step));
        $marks = [];

        for ($value = $step; $value <= $highest; $value += $step) {
            $marks[] = [
                'percent' => round($value * 100 / $highest, 1),
                'label' => 'cout' === $measure ? self::price($value / 1_000_000, $currency) : number_format($value, 0, ',', ' '),
            ];
        }

        return $marks;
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
            QuotaRetry::RETRIED => 'le quota du fournisseur était atteint : le même modèle a été redemandé après une pause',
            'UnsupportedCapability' => 'le modèle choisi ne sait pas faire ce qui était demandé : en choisir un autre pour ce préréglage, dans l\'onglet « Modèles »',
            'NotNormalizableValueException' => 'la réponse du fournisseur n\'avait pas la forme attendue et n\'a pas pu être lue',
            default => 'une erreur imprévue',
        };

        return ['reason' => ucfirst($reason), 'code' => $error];
    }

    /**
     * Les outils que l'application propose au modèle, tels qu'il les voit : leur description, leurs
     * paramètres et le droit qu'ils demandent, avec ce qui risque de l'égarer, les endroits où ils
     * sont proposés et leur réglage. Ceux que l'application ne sert qu'à son serveur MCP y sont, et
     * le disent (`mcp_only`).
     *
     * @return list<array<string, mixed>>
     */
    public function tools(): array
    {
        $offered = $this->toolbox?->getTools() ?? [];
        $tools = [
            ...array_map(fn (Tool $tool): array => $this->toolRow($tool), $offered),
            ...array_map(fn (Tool $tool): array => $this->toolRow($tool, true), $this->mcpOnlyTools(array_map(static fn (Tool $tool): string => $tool->getName(), array_values($offered)))),
        ];

        usort($tools, static fn (array $a, array $b): int => [[] === $a['alerts'], $a['label']] <=> [[] === $b['alerts'], $b['label']]);

        return $tools;
    }

    /**
     * Les outils des boîtes réservées au serveur MCP, sans ceux que l'assistant a déjà sous le même
     * nom : le même outil ne se montre qu'une fois.
     *
     * @param list<string> $known
     *
     * @return list<Tool>
     */
    private function mcpOnlyTools(array $known): array
    {
        $tools = [];

        foreach ($this->mcpToolboxes as $toolbox) {
            foreach ($toolbox->getTools() as $tool) {
                if (!\in_array($tool->getName(), $known, true)) {
                    $known[] = $tool->getName();
                    $tools[] = $tool;
                }
            }
        }

        return $tools;
    }

    /**
     * @param bool $mcpOnly vrai pour un outil que seul le serveur MCP de l'application sert : ses droits se décident là-bas
     *
     * @return array<string, mixed>
     */
    private function toolRow(Tool $tool, bool $mcpOnly = false): array
    {
        $class = $tool->getReference()->getClass();
        // Le modèle ne voit pas les paramètres remplis par le contexte : la page ne les montre ni ne les juge.
        $parameters = ContextArguments::hidden($tool)->getParameters() ?? [];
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

        if (true === $hints->destructiveHint && true !== $hints->readOnlyHint && null === $permission && !$mcpOnly) {
            $alerts[] = 'Il peut détruire, et aucun droit ne le garde.';
        }

        return [
            'name' => $tool->getName(),
            'label' => self::toolLabel($tool),
            'description' => $tool->getDescription(),
            'class' => $class.'::'.$tool->getReference()->getMethod(),
            'permission' => $permission,
            'allowed' => $mcpOnly ? null : $this->access?->allows($tool->getName(), $class),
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
            'mcp_only' => $mcpOnly,
            'places' => $mcpOnly ? null : $this->placesOf($tool),
            'mode' => $mcpOnly || is_subclass_of($class, NeedsFeature::class) ? null : (false === $this->features?->toolOn($tool->getName()) ? FeatureMode::Off : FeatureMode::On)->value,
            'parameters' => $rows,
            'alerts' => $alerts,
        ];
    }

    /**
     * Les noms des outils qu'une option commande : coupée, elle les retire à l'assistant.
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
     * Les noms des outils qu'aucune option ne commande : ils ont leur propre réglage.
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
        $next = false === $place || !isset($run[$place + 1]) ? null : $this->traceOf($run[$place + 1]->id);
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
    public function settingsView(bool $limits = true): array
    {
        $current = $this->store->current();
        $document = $current->document ?? [];
        /** @var array<string, array<string, mixed>> $models */
        $models = $document['models'] ?? [];
        /** @var array<string, array{model?: string, fallbacks?: list<string>, thinking?: ?string}> $roles */
        $roles = $document['roles'] ?? [];
        /** @var array<string, array{preset?: ?string, model?: ?string, fallbacks?: list<string>, thinking?: ?string, rounds?: ?int, answer?: ?float}> $own */
        $own = $document['purposes'] ?? [];
        /** @var array{daily?: ?float, answer?: ?float, purposes?: array<string, float>, person_hourly?: ?int, mcp_per_minute?: ?int, accounts?: array{monthly?: float}} $ceilings */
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
                'stages' => self::stageRows($purpose, $own, $presets, $document),
                'preset' => \is_string($own[(string) $purpose->value]['preset'] ?? null) ? $own[(string) $purpose->value]['preset'] : null,
                'declared_preset' => $purpose instanceof PresetPurpose && null !== $purpose->preset() && isset($presets[$purpose->preset()]) ? (string) ($presets[$purpose->preset()]['label'] ?? $purpose->preset()) : null,
                'model' => $own[(string) $purpose->value]['model'] ?? null,
                'fallbacks' => $own[(string) $purpose->value]['fallbacks'] ?? [],
                'fallback' => $own[(string) $purpose->value]['fallbacks'][0] ?? null,
                'thinking' => $own[(string) $purpose->value]['thinking'] ?? null,
                'rounds' => $own[(string) $purpose->value]['rounds'] ?? null,
                'answer' => null === ($answer = $own[(string) $purpose->value]['answer'] ?? null) ? null : self::price($answer, $currency),
                'ceiling' => null === ($ceiling = $ceilings['purposes'][(string) $purpose->value] ?? null) ? null : self::price($ceiling, $currency),
                'given' => self::given($document, $purpose),
                'quota_retry' => self::quotaRetryText($current?->settings()->quotaRetryFor($purpose)),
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
            'account_monthly' => $ceilings['accounts']['monthly'] ?? null,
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
            'protections' => array_map(static fn (array $protection): array => [
                'label' => $protection['label'],
                'description' => $protection['description'],
                'mode' => ($protection['active'] ? FeatureMode::On : FeatureMode::Off)->value,
            ], $this->protections?->all() ?? []),
            'protection_modes' => [FeatureMode::On->value => 'Active', FeatureMode::Off->value => 'Coupée'],
            'tools' => $this->tools(),
            'tool_modes' => [FeatureMode::On->value => 'Proposé', FeatureMode::Off->value => 'Désactivé'],
            'modes' => array_combine(
                array_map(static fn (FeatureMode $mode): string => $mode->value, FeatureMode::cases()),
                array_map(static fn (FeatureMode $mode): string => $mode->label(), FeatureMode::cases()),
            ),
            'faults' => $this->editor->faultsOfCurrent(),
            'warnings' => $this->editor->warningsOfCurrent(),
            'limits' => !$limits ? null : ($this->limits ?? new LimitCards($this->store, $this->log, $this->clock, $this->purposes, $this->quota, $this->names, $this->toolbox))->all(),
        ];
    }

    /**
     * Le document en vigueur, complété par le formulaire rapide : le modèle et la réflexion de
     * chaque rôle et de chaque usage, les deux plafonds, et le réglage de chaque option et de chaque
     * protection. Une protection que le formulaire laisse telle qu'il l'a montrée (`protections_shown`)
     * garde le réglage en vigueur : une page restée ouverte ne défait pas ce qui a changé depuis.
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

            if ([] === array_filter($own, static fn (mixed $value): bool => !\in_array($value, [null, false, []], true))) {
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

        if (\array_key_exists('account_monthly', $form)) {
            $monthly = $amount($form['account_monthly']);

            if (null === $monthly) {
                unset($document['ceilings']['accounts']['monthly']);
            } else {
                $document['ceilings']['accounts']['monthly'] = $monthly;
            }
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
            $platform = $this->platformOf($known, \is_array($document['models'] ?? null) ? $document['models'] : []);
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

        $protections = $this->protections?->all() ?? [];
        $shown = \is_array($form['protections_shown'] ?? null) ? $form['protections_shown'] : [];

        foreach (\is_array($form['protections'] ?? null) ? $form['protections'] : [] as $protection => $mode) {
            if (isset($protections[$protection]) && \is_string($mode) && $mode !== ($shown[$protection] ?? null)) {
                $document['protections'][$protection] = $mode;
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
            'author' => self::authorLabel($version->author),
            'note' => $version->note,
            'current' => $current?->id === $version->id,
        ];
    }

    /**
     * Ce qui changerait si ces réglages remplaçaient ceux en vigueur, chaque réglage nommé en mots
     * (nul quand le paquet ne sait pas le dire), ses valeurs aussi.
     *
     * @param array<string, mixed> $to
     *
     * @return list<array{name: ?string, path: string, before: ?string, after: ?string}>
     */
    public function changesTo(array $to): array
    {
        $changes = self::changes($this->currentDocument() ?? [], $to);
        $words = new SettingWords($this->names, $this->toolNamesFor($changes), array_map(static fn (array $protection): string => $protection['label'], $this->protections?->all() ?? []));

        return array_map(static function (array $change) use ($words): array {
            $path = explode(self::PATH_SEPARATOR, $change['path']);
            $value = static fn (?string $json): ?string => null === $json ? null : $words->value($path, json_decode($json, true));

            return ['name' => $words->name($path), 'path' => $change['path'], 'before' => $value($change['before']), 'after' => $value($change['after'])];
        }, $changes);
    }

    /**
     * Le nom lisible des outils, par nom technique, quand un de ces changements règle un outil ou un
     * geste. Une boîte à outils en panne n'en donne pas : ses outils gardent leur nom technique.
     *
     * @param list<array{path: string, before: ?string, after: ?string}> $changes
     *
     * @return array<string, string>
     */
    private function toolNamesFor(array $changes): array
    {
        $named = [];

        if (!array_any($changes, static fn (array $change): bool => str_starts_with($change['path'], 'tools'.self::PATH_SEPARATOR) || str_starts_with($change['path'], 'ceilings'.self::PATH_SEPARATOR.'gestures'.self::PATH_SEPARATOR))) {
            return $named;
        }

        foreach ([$this->toolbox, ...$this->mcpToolboxes] as $toolbox) {
            try {
                foreach ($toolbox?->getTools() ?? [] as $tool) {
                    $named[$tool->getName()] ??= self::toolLabel($tool);
                }
            } catch (\Throwable) {
                continue;
            }
        }

        return $named;
    }

    /** Ce qui sépare les clés d'un chemin de réglage. */
    private const string PATH_SEPARATOR = ' › ';

    /**
     * Ce qui change dans les réglages en passant de l'un à l'autre, réglage par réglage, avec la
     * valeur d'avant et celle d'après (nulle quand le réglage n'est pas réglé d'un côté : absent,
     * nul, faux ou vide, ce qui revient au même).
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
            $path = '' === $prefix ? (string) $key : $prefix.self::PATH_SEPARATOR.$key;

            if (\is_array($value)) {
                $flat += self::flatten($value, $path);
            } elseif (null !== $value && false !== $value) {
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

        if (null !== RemoteTool::serverOf($tool)) {
            return RemoteTool::labelOf($tool);
        }

        return is_subclass_of($class, Labeled::class) ? $class::label() : ucfirst(str_replace(['_', '-'], ' ', $tool->getName()));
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

    private static function quotaRetryText(?QuotaRetry $retry): ?string
    {
        if (null === $retry) {
            return null;
        }

        $seconds = static fn (float $value): string => str_replace('.', ',', (string) round($value, 1)).' s';

        return \sprintf(
            '%s après %s, %s',
            1 === $retry->times ? '1 nouvel essai' : $retry->times.' nouveaux essais',
            $seconds($retry->seconds).($retry->times > 1 ? ' puis le double à chaque fois' : ''),
            null === $retry->longest
                ? \sprintf('%s d\'attente au plus (%s sans personne devant l\'écran)', $seconds(QuotaRetry::WATCHED), $seconds(QuotaRetry::UNWATCHED))
                : $seconds($retry->longest).' d\'attente au plus',
        );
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
     * @param array<string, mixed>    $document
     *
     * @return list<array{name: string, title: string, declared_preset: string, declared_thinking: ?string, role: ?string, model: ?string, thinking: ?string, fallbacks: list<string>, given: array{model: ?string, fallback: string, thinking: string}}>
     */
    private static function stageRows(Purpose $purpose, array $own, array $presets, array $document): array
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
                'given' => self::given($document, $purpose, $stage->name),
            ];
        }

        return $rows;
    }

    /**
     * Ce qu'une tâche, ou un de ses étages, reçoit pour chaque choix laissé « comme son type » :
     * les réglages relus sans ce choix.
     *
     * @param array<string, mixed> $document
     *
     * @return array{model: ?string, fallback: string, thinking: string}
     */
    private static function given(array $document, Purpose $purpose, ?string $stage = null): array
    {
        if ([] === $document) {
            return ['model' => null, 'fallback' => 'aucun', 'thinking' => 'au choix du modèle'];
        }

        $value = (string) $purpose->value;
        $without = static function (array $emptied) use ($document, $value, $stage): Settings {
            if (null === $stage && isset($document['purposes'][$value])) {
                $document['purposes'][$value] = $emptied + $document['purposes'][$value];
            } elseif (isset($document['purposes'][$value]['stages'][$stage])) {
                $document['purposes'][$value]['stages'][$stage] = $emptied + $document['purposes'][$value]['stages'][$stage];
            }

            return Settings::fromDocument($document);
        };
        $typed = $without(['model' => null, 'fallbacks' => []]);
        $route = $typed->routeFor($purpose, $stage);
        $thinking = $without(['thinking' => null])->routeFor($purpose, $stage);
        $type = $document['presets'][$typed->presetOf($purpose) ?? ''] ?? $document['roles'][$purpose->role()->value] ?? [];
        // Le modèle de secours du type ne suit que le modèle du type.
        $backup = \is_string($document['purposes'][$value]['model'] ?? null) ? null : $type['fallbacks'][0] ?? null;

        return [
            'model' => null === $route ? null : self::modelLabel('' === $route->name ? $route->model : $route->name, $route->model),
            'fallback' => null === $backup ? 'aucun' : self::modelLabel($backup, $typed->model($backup)->model ?? $backup),
            'thinking' => null === $thinking?->thinking || !$thinking->family->setsThinking() ? 'au choix du modèle' : self::THINKING[KnownModels::closestThinking($thinking->model, $thinking->thinking)->value],
        ];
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
            $maker = $this->makerOf($model);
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
     * Le fournisseur sous lequel un modèle se range : le nom que l'application donne à sa plateforme,
     * sinon le fabricant de sa famille.
     *
     * @param array<array-key, mixed> $model
     */
    private function makerOf(array $model): string
    {
        $platform = \is_string($model['platform'] ?? null) ? $model['platform'] : '';
        $family = \is_string($model['family'] ?? null) ? $model['family'] : '';

        return $this->platformLabels[$platform] ?? self::MAKERS[$family] ?? 'Autres';
    }

    /**
     * La plateforme qui servirait un modèle du catalogue : la sienne, quand il n'en a qu'une et que
     * l'application l'a branchée, sinon celle d'un modèle des réglages de la même famille.
     *
     * @param array<array-key, mixed> $models les modèles des réglages
     */
    private function platformOf(KnownModel $known, array $models): ?string
    {
        if (null !== $known->platform) {
            return \in_array($known->platform, $this->platforms, true) ? $known->platform : null;
        }

        foreach ($models as $model) {
            if (\is_array($model) && ($model['family'] ?? null) === $known->family && \is_string($model['platform'] ?? null)) {
                return $model['platform'];
            }
        }

        return null;
    }

    /**
     * La liste de tous les modèles des fournisseurs branchés : ceux des réglages, activés, et ceux que
     * le paquet connaît pour une famille ou une plateforme déjà branchée, à activer. Filtrée et triée comme demandé.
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
        $rows = [];

        foreach ($models as $alias => $model) {
            $alias = (string) $alias;
            $id = \is_string($model['model'] ?? null) && '' !== $model['model'] ? $model['model'] : $alias;
            $known = KnownModels::find($id);
            $row = $this->modelRow($alias, $model);

            $rows[] = [
                'id' => $id,
                'alias' => $alias,
                'label' => $known->label ?? $id,
                'maker' => $this->makerOf($model),
                'kind' => $known?->kind,
                'abilities' => $known?->abilityLabels() ?? [],
                'context' => $known?->context,
                'input' => $row['price']['input'] ?? null,
                'output' => $row['price']['output'] ?? null,
                'input_shown' => null === $row['price'] ? '—' : self::price($row['price']['input'], $row['price']['currency']),
                'output_shown' => null === $row['price'] ? '—' : self::price($row['price']['output'], $row['price']['currency']),
                'platform' => $row['platform'],
                'platform_label' => $row['platform_label'],
                'region' => $row['region'],
                'region_label' => self::regionLabel($row['region']),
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
            $platform = $this->platformOf($known, $models);

            if ([] !== $configured || null === $platform) {
                continue;
            }

            $rows[] = [
                'id' => $known->id,
                'alias' => null,
                'label' => $known->label,
                'maker' => $this->makerOf(['family' => $known->family, 'platform' => $platform]),
                'kind' => $known->kind,
                'abilities' => $known->abilityLabels(),
                'context' => $known->context,
                'input' => $known->prices[0]['input'],
                'output' => $known->prices[0]['output'],
                'input_shown' => self::price($known->prices[0]['input'], $known->currency),
                'output_shown' => self::price($known->prices[0]['output'], $known->currency),
                'platform' => $platform,
                'platform_label' => $this->platformLabels[$platform] ?? self::platformLabel($platform),
                'region' => $known->region,
                'region_label' => self::regionLabel($known->region),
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
     * @param string $name le nom de l'entrée dans les réglages, quand la ligne en a une : le même modèle
     *                     peut y figurer plusieurs fois, servi par plusieurs plateformes. Vide, c'est la
     *                     première entrée de ce modèle.
     *
     * @return array{0: array<string, mixed>, 1: list<string>}
     */
    public function toggleModel(string $id, bool $enable, string $name = ''): array
    {
        $document = $this->store->current()->document ?? [];
        /** @var array<string, array<string, mixed>> $models */
        $models = $document['models'] ?? [];
        $alias = null;

        foreach ($models as $each => $model) {
            if (('' === $name || $name === (string) $each) && (\is_string($model['model'] ?? null) && '' !== $model['model'] ? $model['model'] : (string) $each) === $id) {
                $alias = (string) $each;
                break;
            }
        }

        if ($enable) {
            $known = KnownModels::find($id);

            if (null === $alias && null !== $known && !isset($models[$known->id])) {
                $platform = $this->platformOf($known, $models);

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
     * L'entrée visée portait un nom à elle et a quitté les réglages : la réactiver demanderait son prix,
     * sa région et sa plateforme, que seule une version d'avant connaît.
     */
    public function hasLeft(string $id, string $name): bool
    {
        return '' !== $name && $id !== $name && !isset($this->store->current()->document['models'][$name]);
    }

    /**
     * Ce qui emploie chaque modèle des réglages : un préréglage, une tâche ou l'étape d'une tâche,
     * comme modèle ou comme modèle de secours.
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

        foreach (\is_array($document['presets'] ?? null) ? $document['presets'] : [] as $preset => $entry) {
            $note($entry, 'préréglage '.(\is_array($entry) && \is_string($entry['label'] ?? null) ? $entry['label'] : (string) $preset));
        }

        foreach (\is_array($document['purposes'] ?? null) ? $document['purposes'] : [] as $purpose => $entry) {
            $task = 'tâche '.$this->names->name((string) $purpose);
            $note($entry, $task);

            foreach (\is_array($entry) && \is_array($entry['stages'] ?? null) ? $entry['stages'] : [] as $stage => $at) {
                $note($at, $task.' (étape « '.$this->names->stage((string) $purpose, (string) $stage).' »)');
            }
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
            KnownModels::OVH_PLATFORM === $platform => 'OVHcloud',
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
            'platform_label' => \is_string($model['platform'] ?? null) ? $this->platformLabels[$model['platform']] ?? self::platformLabel($model['platform']) : '',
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
            'region' => self::regionLabel($record->region),
            'duration' => DailyReport::seconds($record->durationMs),
            'input' => $record->inputTokens + $record->cacheReadTokens + $record->cacheWriteTokens,
            'output' => $record->outputTokens + $record->thinkingTokens,
            'spent' => self::costOf($record, $record->referenceCost()),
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
                    'author' => self::authorLabel($version->author),
                    'note' => $version->note,
                    'current' => $version->id === $history[0]->id,
                ];
            }
        }

        return null;
    }

    /**
     * La trace d'un appel, tant qu'elle n'a pas passé l'âge où elle s'efface.
     */
    private function traceOf(string $callId): ?CallTrace
    {
        $trace = $this->traces?->get($callId);

        return null !== $trace && null !== $this->traceDays && $trace->recordedAt < $this->clock->now()->modify(\sprintf('-%d days', $this->traceDays)) ? null : $trace;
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
     * Les endroits où un outil est proposé, quand l'application place ses outils ; nul sinon.
     *
     * @return list<string>|null
     */
    private function placesOf(Tool $tool): ?array
    {
        if (!$this->places->declared()) {
            return null;
        }

        $server = RemoteTool::serverOf($tool);

        return array_values(array_filter($this->places->places(), fn (string $place): bool => null === $server ? $this->places->offers($tool->getName(), $place) : $this->places->offersServer($server, $place)));
    }

    /**
     * Les derniers appels MCP, reçus par le serveur de l'application ou faits à un serveur
     * distant, du plus récent au plus ancien.
     *
     * @return list<array<string, mixed>>
     */
    public function mcpCalls(int $limit = 30): array
    {
        return array_map(static fn (McpCall $call): array => [
            'at' => $call->calledAt->format('d/m/Y H:i'),
            'tool' => $call->tool,
            'server' => $call->server,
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
