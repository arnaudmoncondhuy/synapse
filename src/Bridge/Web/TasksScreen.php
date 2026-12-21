<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Web;

use ArnaudMoncondhuy\Synapse\Bridge\Report\DailyReport;
use ArnaudMoncondhuy\Synapse\CallLog;
use ArnaudMoncondhuy\Synapse\Editing\KnownModel;
use ArnaudMoncondhuy\Synapse\Editing\KnownModels;
use ArnaudMoncondhuy\Synapse\InitiativeOutcome;
use ArnaudMoncondhuy\Synapse\LabelledPurpose;
use ArnaudMoncondhuy\Synapse\Money;
use ArnaudMoncondhuy\Synapse\NeedsAbilities;
use ArnaudMoncondhuy\Synapse\Purpose;
use ArnaudMoncondhuy\Synapse\Schedule\TaskBook;
use ArnaudMoncondhuy\Synapse\Schedule\Timing;
use ArnaudMoncondhuy\Synapse\ScheduledTask;
use ArnaudMoncondhuy\Synapse\ScheduledTasks;
use ArnaudMoncondhuy\Synapse\ScheduledTaskState;
use ArnaudMoncondhuy\Synapse\Settings;
use ArnaudMoncondhuy\Synapse\SettingsStore;
use ArnaudMoncondhuy\Synapse\Stage;
use ArnaudMoncondhuy\Synapse\StagedPurpose;
use ArnaudMoncondhuy\Synapse\Task;
use ArnaudMoncondhuy\Synapse\TaskPasses;
use ArnaudMoncondhuy\Synapse\Trigger;
use ArnaudMoncondhuy\Synapse\TriggerKind;
use ArnaudMoncondhuy\Synapse\Turns;
use Psr\Clock\ClockInterface;

/**
 * Ce que montre l'onglet « Tâches », prêt à afficher : les tâches que l'application déclare, avec
 * ce qui les lance, leur prochain passage, leurs tours, leur niveau, leur modèle et ce qu'elles ont
 * coûté sur sept jours ; puis les tâches que l'assistant a posées lui-même.
 */
final readonly class TasksScreen
{
    /** Combien de tâches posées par l'assistant la page montre. */
    public const int SHOWN = 100;

    /**
     * @param class-string<Purpose> $purposes
     * @param bool                  $offered  vrai quand l'assistant peut poser des tâches
     */
    public function __construct(
        private TaskBook $book,
        private ScheduledTasks $scheduled,
        private TaskPasses $passes,
        private CallLog $log,
        private SettingsStore $store,
        private ClockInterface $clock,
        private Timing $timing,
        private string $purposes,
        private bool $offered = false,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function view(): array
    {
        $now = $this->clock->now();
        $settings = $this->store->current()?->settings();
        $own = $this->store->current()?->document['purposes'] ?? [];
        $week = $this->week($now);
        $tasks = $this->book->all();
        $declared = [];

        foreach ($tasks as $task) {
            $declared[] = $this->declaredRow($task, $settings, \is_array($own) ? $own : [], $week, $now);
        }

        $covered = array_flip(array_map(static fn (Task $task): string => (string) $task->purpose->value, $tasks));
        $undeclared = [];

        foreach ($this->purposes::cases() as $purpose) {
            if (!isset($covered[(string) $purpose->value])) {
                $undeclared[] = ['value' => (string) $purpose->value, 'title' => $purpose instanceof LabelledPurpose ? $purpose->label() : (string) $purpose->value] + $this->model($purpose, $settings, \is_array($own) ? $own : []) + $this->spent($week, (string) $purpose->value);
            }
        }

        return [
            'declared' => $declared,
            'undeclared' => $undeclared,
            'faults' => $this->book->faults(),
            'posed' => array_map(fn (ScheduledTask $task): array => $this->posedRow($task, $now), $this->scheduled->latest(self::SHOWN)),
            'offered' => $this->offered,
            'timezone' => $this->timing->zone->getName(),
            'ability_labels' => KnownModel::ABILITIES,
            'ability_icons' => KnownModel::ABILITY_ICONS,
        ];
    }

    /**
     * Arrête une tâche posée par l'assistant.
     *
     * @return bool faux quand elle n'était plus en cours
     */
    public function stop(string $id, string $by): bool
    {
        return $this->scheduled->stop($id, $by, $this->clock->now());
    }

    /**
     * @param array<array-key, mixed>                                           $own
     * @param array<string, array{calls: int, failed: int, spent: list<Money>}> $week
     *
     * @return array<string, mixed>
     */
    private function declaredRow(Task $task, ?Settings $settings, array $own, array $week, \DateTimeImmutable $now): array
    {
        $runner = null !== $this->book->runnerOf($task->name);
        $last = $runner ? $this->passes->last($task->name) : null;
        $sample = $this->book->sampleOf($task);
        $purpose = $task->purpose;
        $triggers = array_map(fn (Trigger $trigger): array => $this->triggerRow($trigger, $runner, $now), $task->triggers);
        $model = $this->model($purpose, $settings, $own);

        return [
            'name' => $task->name,
            'value' => (string) $purpose->value,
            'title' => $task->title(),
            'named' => $task->title() !== (string) $purpose->value,
            'about' => $task->about,
            'needs' => $purpose instanceof NeedsAbilities ? array_values(array_unique($purpose->needs())) : [],
            'triggers' => $triggers,
            'when' => array_values(array_unique(array_column($triggers, 'short'))),
            'model_short' => self::shortModels($model),
            'turns' => $this->turns($task->turns, $purpose, $settings),
            'runner' => $runner,
            'last_pass' => null === $last ? null : ['at' => $this->timing->moment($last->slot, $now), 'succeeded' => $last->succeeded],
            'sample' => null === $sample ? null : [
                'sends' => $sample->sends,
                'instructions' => $sample->instructions,
                'format' => $sample->format,
                'example' => $sample->example,
                'last_sent' => $sample->lastSent,
                'last_sent_at' => null === $sample->lastSentAt ? null : $this->timing->moment($sample->lastSentAt, $now),
            ],
        ] + $model + $this->spent($week, (string) $purpose->value);
    }

    /**
     * Le modèle de la tâche en un mot, ou ceux de ses étages dans l'ordre où ils servent
     * (« Haiku → Sonnet ») ; deux étages de suite au même modèle n'en font qu'un.
     *
     * @param array{model: ?string, stages: list<array{model: ?string}>} $model
     */
    private static function shortModels(array $model): ?string
    {
        $ids = [] === $model['stages'] ? [$model['model']] : array_column($model['stages'], 'model');
        $names = [];

        foreach ($ids as $id) {
            if (null === $id || '' === $id) {
                continue;
            }

            $name = KnownModels::find($id)?->shortLabel() ?? $id;

            if (end($names) !== $name) {
                $names[] = $name;
            }
        }

        return [] === $names ? null : implode(' → ', $names);
    }

    /**
     * Ce qui lance la tâche en quelques mots : l'heure d'une horloge sans le détail de ses minutes
     * (« toutes les 15 min »), la première proposition de la phrase d'un événement.
     */
    private static function shortTrigger(Trigger $trigger, ?string $text): string
    {
        if (null !== $text) {
            return (string) preg_replace(['/, aux minutes .*$/u', '/ minutes\b/u'], ['', ' min'], $text);
        }

        return trim((string) preg_replace('/\s*[,(:;].*$/u', '', (string) $trigger->sentence));
    }

    /**
     * @return array<string, mixed>
     */
    private function triggerRow(Trigger $trigger, bool $runner, \DateTimeImmutable $now): array
    {
        $next = $trigger->isClock() ? $this->timing->next($trigger, $now) : null;
        $text = TriggerKind::Clock === $trigger->kind ? $this->timing->describe($trigger) : null;

        return [
            'kind' => $trigger->kind->value,
            'kind_label' => $trigger->kind->label(),
            'text' => $text,
            'short' => self::shortTrigger($trigger, $text),
            'cron' => $trigger->cron,
            'every' => $trigger->every,
            'event' => $trigger->event,
            'command' => $trigger->command,
            'sentence' => $trigger->sentence,
            'next' => null === $next ? null : $this->timing->moment($next, $now),
            'by_synapse' => $runner && $trigger->isClock(),
        ];
    }

    private function turns(Turns $turns, Purpose $purpose, ?Settings $settings): string
    {
        $count = match (true) {
            1 === $turns->max => 'Un seul appel',
            null === $turns->max => \sprintf('Jusqu\'à %d allers-retours, d\'après les réglages de la tâche', $settings?->roundsFor($purpose) ?? Settings::DEFAULT_ROUNDS),
            default => \sprintf('Jusqu\'à %d appels', $turns->max),
        };

        return null === $turns->sentence ? $count : $count.' : '.$turns->sentence;
    }

    /**
     * Le préréglage et le modèle de la tâche d'après les réglages.
     *
     * @param array<array-key, mixed> $own
     *
     * Une tâche à étages ({@see StagedPurpose}) les donne chacun, dans l'ordre où ils servent
     *
     * @return array{preset: string, model: ?string, model_name: ?string, own: bool, thinking: ?string, stages: list<array{name: string, title: string, preset: string, model: ?string, model_name: ?string, own: bool, thinking: ?string}>}
     */
    private function model(Purpose $purpose, ?Settings $settings, array $own): array
    {
        $route = $settings?->routeFor($purpose);
        $mine = $own[(string) $purpose->value] ?? null;
        $ownModel = \is_array($mine) && \is_string($mine['model'] ?? null) && '' !== $mine['model'];
        $stages = [];

        foreach (Stage::of($purpose) as $stage) {
            $at = $settings?->routeFor($purpose, $stage->name);
            $preset = $settings?->presetOf($purpose, $stage->name);
            $level = null !== $preset ? null : (null === $settings ? ($stage->role ?? $purpose->role()) : $settings->startingPresetOf($purpose, $stage->name));

            $stages[] = [
                'name' => $stage->name,
                'title' => $stage->title(),
                'preset' => null !== $preset ? ($settings->presets()[$preset] ?? $preset) : (null === $level ? '' : AdminScreen::SHORT_ROLES[$level->value]),
                'model' => $at?->model,
                'model_name' => $at?->name,
                'own' => null === $level && null === $preset,
                'thinking' => null === $at?->thinking ? null : AdminScreen::THINKING[$at->thinking->value],
            ];
        }

        $preset = $settings?->presetOf($purpose);

        return [
            'preset' => null !== $preset ? ($settings->presets()[$preset] ?? $preset) : AdminScreen::SHORT_ROLES[$purpose->role()->value],
            'model' => $route?->model,
            'model_name' => $route?->name,
            'own' => $ownModel,
            'thinking' => null === $route?->thinking ? null : AdminScreen::THINKING[$route->thinking->value],
            'stages' => $stages,
        ];
    }

    /**
     * @param array<string, array{calls: int, failed: int, spent: list<Money>}> $week
     *
     * @return array{calls: int, failed: int, spent: string}
     */
    private function spent(array $week, string $value): array
    {
        $seen = $week[$value] ?? ['calls' => 0, 'failed' => 0, 'spent' => []];

        return ['calls' => $seen['calls'], 'failed' => $seen['failed'], 'spent' => DailyReport::money(DailyReport::total($seen['spent']))];
    }

    /**
     * Les appels de chaque usage sur sept jours, aujourd'hui compris.
     *
     * @return array<string, array{calls: int, failed: int, spent: list<Money>}>
     */
    private function week(\DateTimeImmutable $now): array
    {
        $perPurpose = [];

        foreach (DailyReport::byDay($this->log->tally($now->setTime(0, 0)->modify('-6 days'))) as $rows) {
            foreach ($rows as $row) {
                $known = $perPurpose[$row['purpose']] ?? ['calls' => 0, 'failed' => 0, 'spent' => []];
                $perPurpose[$row['purpose']] = ['calls' => $known['calls'] + $row['calls'], 'failed' => $known['failed'] + $row['failed'], 'spent' => [...$known['spent'], ...$row['spent']]];
            }
        }

        return $perPurpose;
    }

    /**
     * @return array<string, mixed>
     */
    private function posedRow(ScheduledTask $task, \DateTimeImmutable $now): array
    {
        $outcome = null === $task->lastOutcome ? null : InitiativeOutcome::tryFrom($task->lastOutcome);

        return [
            'id' => $task->id,
            'title' => $task->title,
            'instruction' => $task->instruction,
            'account' => $task->account,
            'conversation' => $task->conversation,
            'subject' => $task->subject,
            'purpose' => $task->purpose,
            'repeat' => null === $task->every ? 'une fois' : Trigger::inWords($task->every),
            'next' => null === $task->nextAt ? null : $this->timing->moment($task->nextAt, $now),
            'created' => $this->timing->moment($task->createdAt, $now),
            'run' => $task->run,
            'passes' => $task->passes,
            'last' => null === $task->lastAt ? null : $this->timing->moment($task->lastAt, $now),
            'outcome' => $outcome?->label(),
            'state' => $task->state->label(),
            'tone' => match ($task->state) {
                ScheduledTaskState::Active => 'info',
                ScheduledTaskState::Done => 'success',
                ScheduledTaskState::Stopped => null,
            },
            'active' => ScheduledTaskState::Active === $task->state,
            'stopped' => null === $task->stoppedAt ? null : $this->timing->moment($task->stoppedAt, $now).(null === $task->stoppedBy ? '' : ', par '.$task->stoppedBy),
        ];
    }
}
