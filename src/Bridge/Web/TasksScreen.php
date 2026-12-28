<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Web;

use ArnaudMoncondhuy\Synapse\Editing\KnownModel;
use ArnaudMoncondhuy\Synapse\Editing\KnownModels;
use ArnaudMoncondhuy\Synapse\InitiativeOutcome;
use ArnaudMoncondhuy\Synapse\ModelRoute;
use ArnaudMoncondhuy\Synapse\NeedsAbilities;
use ArnaudMoncondhuy\Synapse\Purpose;
use ArnaudMoncondhuy\Synapse\PurposeNames;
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
 * Ce que montre la liste de l'onglet « Tâches », prêt à afficher : une fiche par tâche, avec ce que
 * l'application en déclare (ce qui la lance, son prochain passage, ses tours, son niveau, son
 * modèle) et ce que le journal en a vu sur la durée choisie, compté par la carte ({@see MapScreen}).
 * Un usage qu'aucune tâche ne déclare a sa fiche aussi. Viennent ensuite les tâches que l'assistant a
 * posées lui-même.
 */
final readonly class TasksScreen
{
    /** Combien de tâches posées par l'assistant la page montre. */
    public const int SHOWN = 100;

    /** Ce que le journal dit d'une tâche qui n'a pas servi. */
    private const array NOT_SEEN = ['count' => null, 'failed' => 0, 'models' => [], 'triggers' => [], 'tools_called' => [], 'tools_unused' => [], 'reads' => null, 'launches' => []];

    /**
     * @param class-string<Purpose> $purposes
     * @param bool                  $offered  vrai quand l'assistant peut poser des tâches
     */
    public function __construct(
        private TaskBook $book,
        private ScheduledTasks $scheduled,
        private TaskPasses $passes,
        private MapScreen $map,
        private SettingsStore $store,
        private ClockInterface $clock,
        private Timing $timing,
        private string $purposes,
        private PurposeNames $names,
        private bool $offered = false,
        private ?PromptScreen $prompts = null,
    ) {
    }

    /**
     * @param string $period la durée que les comptes couvrent, une clé de {@see MapScreen::PERIODS}
     *
     * @return array<string, mixed>
     */
    public function view(string $period = MapScreen::DEFAULT_PERIOD): array
    {
        $now = $this->clock->now();
        $settings = $this->store->current()?->settings();
        $own = $this->store->current()?->document['purposes'] ?? [];
        $own = \is_array($own) ? $own : [];
        $map = $this->map->view($period);
        /** @var array<string, array<string, mixed>> $seen */
        $seen = array_column($map['tasks'], null, 'key');
        $declared = $this->book->all();
        $rows = [];

        foreach ($declared as $task) {
            $rows[] = $this->declaredRow($task, $declared, $settings, $own, $seen[$task->name] ?? self::NOT_SEEN, $now);
            unset($seen[$task->name]);
        }

        $covered = array_flip(array_map(static fn (Task $task): string => (string) $task->purpose->value, $declared));

        foreach ($this->purposes::cases() as $purpose) {
            $value = (string) $purpose->value;

            if (!isset($covered[$value])) {
                $key = MapScreen::keyOfPurpose($value);
                $rows[] = $this->undeclaredRow($value, $purpose, $settings, $own, $seen[$key] ?? self::NOT_SEEN);
                unset($seen[$key]);
            }
        }

        foreach ($seen as $card) {
            $rows[] = $this->undeclaredRow((string) $card['value'], null, $settings, $own, $card);
        }

        return [
            'tasks' => $rows,
            'declares' => [] !== $declared,
            'posed' => array_map(fn (ScheduledTask $task): array => $this->posedRow($task, $now), $this->scheduled->latest(self::SHOWN)),
            'offered' => $this->offered,
            'ability_labels' => KnownModel::ABILITIES,
            'ability_icons' => KnownModel::ABILITY_ICONS,
        ] + array_intersect_key($map, array_flip(['period', 'periods', 'since', 'calls_period', 'timezone', 'cut', 'read', 'faults', 'gaps']));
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
     * @param list<Task>              $declared
     * @param array<array-key, mixed> $own
     * @param array<string, mixed>    $seen     ce que le journal a vu de cette tâche
     *
     * @return array<string, mixed>
     */
    private function declaredRow(Task $task, array $declared, ?Settings $settings, array $own, array $seen, \DateTimeImmutable $now): array
    {
        $runner = null !== $this->book->runnerOf($task->name);
        $last = $runner ? $this->passes->last($task->name) : null;
        $sample = $this->book->sampleOf($task);
        $purpose = $task->purpose;
        $counts = array_column($seen['triggers'], 'count', 'id');
        $triggers = array_map(fn (Trigger $trigger): array => $this->triggerRow($trigger, $runner, $now, $counts), $task->triggers);
        $model = $this->model($purpose, $settings, $own);
        $sharing = array_filter($declared, static fn (Task $other): bool => $other !== $task && $other->purpose === $purpose);

        return [
            'id' => MapScreen::anchorOfTask($task->name),
            'name' => $task->name,
            'value' => (string) $purpose->value,
            'title' => $task->title(),
            'named' => $task->title() !== $task->name,
            'declared' => true,
            'known' => true,
            'sharing' => array_values(array_map(static fn (Task $other): string => $other->title(), $sharing)),
            'about' => $task->about,
            'writes' => $task->writes,
            'needs' => $purpose instanceof NeedsAbilities ? array_values(array_unique($purpose->needs())) : [],
            'triggers' => $triggers,
            'other_triggers' => array_values(array_filter($seen['triggers'], static fn (array $trigger): bool => !\in_array($trigger['id'], array_column($triggers, 'id'), true))),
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
        ] + $this->reading($purpose, $task->name, $seen) + $model + $seen;
    }

    /**
     * La fiche d'un usage qu'aucune tâche ne déclare : son modèle d'après les réglages, et ce que le
     * journal en a vu.
     *
     * @param ?Purpose                $purpose nul pour un usage que l'application n'a plus
     * @param array<array-key, mixed> $own
     * @param array<string, mixed>    $seen
     *
     * @return array<string, mixed>
     */
    private function undeclaredRow(string $value, ?Purpose $purpose, ?Settings $settings, array $own, array $seen): array
    {
        $model = null === $purpose ? null : $this->model($purpose, $settings, $own);
        $title = $this->names->name($value);

        return [
            'id' => MapScreen::anchorOfTask(MapScreen::keyOfPurpose($value)),
            'name' => $value,
            'value' => $value,
            'title' => $title,
            'named' => $purpose instanceof Purpose && $title !== $value,
            'declared' => false,
            'known' => null !== $purpose,
            'sharing' => [],
            'about' => null,
            'writes' => [],
            'needs' => $purpose instanceof NeedsAbilities ? array_values(array_unique($purpose->needs())) : [],
            'triggers' => [],
            'other_triggers' => $seen['triggers'],
            'when' => [],
            'model_short' => null === $model ? null : self::shortModels($model),
            'turns' => null,
            'runner' => false,
            'last_pass' => null,
            'sample' => null,
        ] + (null === $purpose ? ['prompts' => []] : $this->reading($purpose, null, $seen)) + ($model ?? ['preset' => null, 'model' => null, 'model_name' => null, 'own' => false, 'thinking' => null, 'region' => null, 'zone' => null, 'stages' => []]) + $seen;
    }

    /**
     * Ce que la tâche donne à lire au modèle : ses consignes modifiables, chacune avec ce que le
     * journal en a mesuré, puis les autres morceaux.
     *
     * @param array<string, mixed> $seen
     *
     * @return array<string, mixed>
     */
    private function reading(Purpose $purpose, ?string $task, array $seen): array
    {
        $prompts = $this->prompts?->rowsOf($purpose, $task) ?? [];
        $reads = $seen['reads'];

        if ([] === $prompts || !\is_array($reads)) {
            return ['prompts' => $prompts];
        }

        $labels = array_column($prompts, 'label');
        $measured = array_filter($reads['pieces'], static fn (array $piece): bool => !$piece['own'] && \in_array($piece['name'], $labels, true));

        return [
            'prompts' => array_map(static fn (array $prompt): array => $prompt + ['read' => array_find($measured, static fn (array $piece): bool => $piece['name'] === $prompt['label'])], $prompts),
            'reads' => ['pieces' => array_values(array_diff_key($reads['pieces'], $measured))] + $reads,
        ];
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
     * @param array<string, ?string> $counts ce que le journal a vu de chaque déclencheur, par son ancre
     *
     * @return array<string, mixed>
     */
    private function triggerRow(Trigger $trigger, bool $runner, \DateTimeImmutable $now, array $counts): array
    {
        $id = MapScreen::anchorOfTrigger($trigger);
        $next = $trigger->isClock() ? $this->timing->next($trigger, $now) : null;
        $text = TriggerKind::Clock === $trigger->kind ? $this->timing->describe($trigger) : null;

        return [
            'id' => $id,
            'count' => $counts[$id] ?? null,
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
     * Le niveau et le modèle de la tâche d'après les réglages.
     *
     * @param array<array-key, mixed> $own
     *
     * Une tâche à étages ({@see StagedPurpose}) les donne chacun, dans l'ordre où ils servent
     *
     * @return array{preset: string, model: ?string, model_name: ?string, own: bool, thinking: ?string, region: ?string, zone: ?string, stages: list<array{name: string, title: string, preset: string, model: ?string, model_name: ?string, own: bool, thinking: ?string}>}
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
                'thinking' => self::thinkingOf($at),
            ];
        }

        $preset = $settings?->presetOf($purpose);

        return [
            'preset' => null !== $preset ? ($settings->presets()[$preset] ?? $preset) : AdminScreen::SHORT_ROLES[$purpose->role()->value],
            'model' => $route?->model,
            'model_name' => $route?->name,
            'own' => $ownModel,
            'thinking' => self::thinkingOf($route),
            'region' => $route?->region,
            'zone' => null === $settings ? null : $settings->zoneFor($purpose)->value,
            'stages' => $stages,
        ];
    }

    /**
     * L'effort de réflexion que ce modèle reçoit, ou nul quand rien ne lui en est dit.
     */
    private static function thinkingOf(?ModelRoute $route): ?string
    {
        return null === $route?->thinking || !$route->family->setsThinking() ? null : AdminScreen::THINKING[KnownModels::closestThinking($route->model, $route->thinking)->value];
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
