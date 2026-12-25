<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Web;

use ArnaudMoncondhuy\Synapse\Bridge\Console\RunTasksCommand;
use ArnaudMoncondhuy\Synapse\Bridge\Report\DailyReport;
use ArnaudMoncondhuy\Synapse\Brief;
use ArnaudMoncondhuy\Synapse\BriefReading;
use ArnaudMoncondhuy\Synapse\CallLog;
use ArnaudMoncondhuy\Synapse\CallQuery;
use ArnaudMoncondhuy\Synapse\CallRecord;
use ArnaudMoncondhuy\Synapse\Editing\KnownModels;
use ArnaudMoncondhuy\Synapse\Money;
use ArnaudMoncondhuy\Synapse\Outcome;
use ArnaudMoncondhuy\Synapse\PurposeNames;
use ArnaudMoncondhuy\Synapse\Role;
use ArnaudMoncondhuy\Synapse\Schedule\TaskBook;
use ArnaudMoncondhuy\Synapse\Schedule\Timing;
use ArnaudMoncondhuy\Synapse\Task;
use ArnaudMoncondhuy\Synapse\Trigger;
use ArnaudMoncondhuy\Synapse\TriggerKind;
use Psr\Clock\ClockInterface;

/**
 * Ce que montre l'onglet « Carte » : ce qui lance chaque tâche de l'IA, tiré de deux sources qui
 * se contrôlent l'une l'autre. Les tâches que le code déclare donnent les liens attendus ; le
 * journal, où chaque appel garde ce qui l'a lancé ({@see \ArnaudMoncondhuy\Synapse\Origin}), donne
 * ceux qui ont servi, avec leurs passages et leur dépense. Un lien déclaré que le journal ne voit
 * pas reste en pointillé ; un appel que les déclarations n'expliquent pas est un écart.
 *
 * Chaque appel garde aussi ce qu'il a donné à lire, morceau par morceau ({@see BriefReading}) :
 * la carte en tire ce que lit chaque tâche, qui lit quoi, et ce qui part sans être nommé.
 *
 * @phpstan-type Tally array{calls: int, failed: int, passes: array<string, true>, spent: list<Money>}
 * @phpstan-type Reads array{calls: int, silent: int, described: int, undescribed: int, pieces: array<string, array{calls: int, signs: int, count: ?int}>}
 */
final readonly class MapScreen
{
    /** Les durées que la carte relit, sous leur nom dans l'adresse : le décalage, puis les mots. */
    public const array PERIODS = ['24h' => ['-1 day', '24 heures'], '3j' => ['-3 days', '3 jours'], '7j' => ['-7 days', '7 jours']];

    public const string DEFAULT_PERIOD = '3j';

    /** Le plus d'appels que la carte relit ; au-delà, elle le dit. */
    public const int READ = 10_000;

    /** Le début des usages du paquet lui-même, comme l'essai des modèles. */
    public const string OWN = 'synapse:';

    /**
     * La part de ce qu'une tâche donne à lire qu'aucun morceau ne nomme, au-delà de laquelle la
     * carte la signale : un réglage de départ, à revoir sur les vrais appels.
     */
    public const float UNDESCRIBED_SHARE = 0.1;

    /** La largeur du dessin, et celle d'un nœud, dans ses propres unités. */
    private const int WIDTH = 960;

    private const int NODE_WIDTH = 330;

    private const int NODE_HEIGHT = 50;

    private const int GAP = 12;

    private const int PAD = 8;

    /** Le plus de caractères que le titre d'un nœud garde ; le titre entier reste dans sa bulle. */
    private const int TITLE_LENGTH = 40;

    public function __construct(
        private TaskBook $book,
        private CallLog $log,
        private ClockInterface $clock,
        private Timing $timing,
        private PurposeNames $names,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function view(string $period = self::DEFAULT_PERIOD): array
    {
        $period = isset(self::PERIODS[$period]) ? $period : self::DEFAULT_PERIOD;
        $now = $this->clock->now();
        $since = $now->modify(self::PERIODS[$period][0]);
        $calls = $this->log->search(new CallQuery(since: $since), self::READ);
        $tasks = $this->book->all();

        $triggers = [];
        $taskNodes = [];
        $links = [];

        foreach ($tasks as $task) {
            $taskNodes[$task->name] = $this->taskNode($task);

            foreach ($task->triggers as $trigger) {
                $key = self::keyOf($trigger);
                $triggers[$key] ??= $this->triggerNode($trigger, $key);
                $triggers[$key]['sentences'][] = ['task' => $task->title(), 'text' => $this->sentenceOf($trigger)];
                $links[$key."\n".$task->name] ??= ['from' => $key, 'to' => $task->name, 'declared' => true, 'tally' => self::tally()];
            }
        }

        $firstOrigin = null;
        $firstBrief = null;

        foreach ($calls as $call) {
            if (null !== $call->origin && (null === $firstOrigin || $call->startedAt < $firstOrigin)) {
                $firstOrigin = $call->startedAt;
            }

            if (null !== $call->brief && (null === $firstBrief || $call->startedAt < $firstBrief)) {
                $firstBrief = $call->startedAt;
            }
        }

        $own = self::tally();
        $total = self::tally();
        $tools = [];
        /** @var array<string, Reads> $reads */
        $reads = [];

        foreach ($calls as $call) {
            if (str_starts_with($call->purpose, self::OWN)) {
                $own = self::add($own, $call);

                continue;
            }

            $total = self::add($total, $call);
            [$task, $trigger] = $this->placeOf($call, $tasks);
            $to = null === $task ? 'purpose:'.$call->purpose : $task->name;

            if (null === $task) {
                $taskNodes[$to] ??= $this->undeclaredTaskNode($call->purpose, $to);
            }

            $from = match (true) {
                null !== $trigger => self::keyOf($trigger),
                null !== $call->origin => 'origin:'.$call->origin."\n".($call->originCase ?? ''),
                null === $firstOrigin || $call->startedAt < $firstOrigin => 'before',
                default => 'none',
            };
            $triggers[$from] ??= $this->observedNode($call, $from);
            $triggers[$from]['tally'] = self::add($triggers[$from]['tally'], $call);

            if (null !== $call->originParent) {
                $triggers[$from]['parents'][$call->originParent] = ($triggers[$from]['parents'][$call->originParent] ?? 0) + 1;
            }

            $taskNodes[$to]['tally'] = self::add($taskNodes[$to]['tally'], $call);
            $taskNodes[$to]['models'][$call->model] = ($taskNodes[$to]['models'][$call->model] ?? 0) + 1;

            foreach ($call->toolsOffered ?? [] as $name) {
                $tools[$to]['offered'][$name] = true;
            }

            foreach ($call->toolsCalled ?? [] as $name) {
                $tools[$to]['called'][$name] = ($tools[$to]['called'][$name] ?? 0) + 1;
            }

            // Une empreinte ne donne rien à lire au modèle : elle n'entre pas dans ce qui est lu.
            $reading = Role::Embedding === $call->role ? null : $call->reading();

            if (null !== $reading) {
                $reads[$to] = self::read($reads[$to] ?? self::noReads(), $reading);
            } elseif (Role::Embedding !== $call->role && null !== $firstBrief && $call->startedAt >= $firstBrief) {
                $reads[$to] ??= self::noReads();
                ++$reads[$to]['silent'];
            }

            $links[$from."\n".$to] ??= ['from' => $from, 'to' => $to, 'declared' => false, 'tally' => self::tally()];
            $links[$from."\n".$to]['tally'] = self::add($links[$from."\n".$to]['tally'], $call);
        }

        $triggers = self::ordered($triggers);
        $layout = self::layout(array_keys($triggers), array_keys($taskNodes));

        return [
            'period' => $period,
            'periods' => array_map(static fn (array $entry): string => $entry[1], self::PERIODS),
            'since' => $this->timing->moment($since, $now),
            'timezone' => $this->timing->zone->getName(),
            'cut' => \count($calls) >= self::READ,
            'read' => self::READ,
            'calls' => $total['calls'],
            'passes' => \count($total['passes']),
            'spent' => self::money($total['spent']),
            'drawing' => $this->drawing($triggers, $taskNodes, $links, $layout),
            'triggers' => array_values(array_map(fn (array $node): array => $this->triggerCard($node, $links, $taskNodes), $triggers)),
            'tasks' => array_values(array_map(fn (array $node): array => $this->taskCard($node, $links, $triggers, $tools[$node['key']] ?? [], $reads[$node['key']] ?? null), $taskNodes)),
            'pieces' => self::whoReadsWhat($reads, $taskNodes),
            'gaps' => $this->gaps($triggers, $taskNodes, $links, $reads),
            'own' => 0 === $own['calls'] ? null : ['calls' => $own['calls'], 'spent' => self::money($own['spent'])],
            'faults' => $this->book->faults(),
        ];
    }

    /**
     * La tâche d'un appel et le déclencheur qui l'a lancé : parmi les tâches de son usage, celle
     * dont un déclencheur colle le mieux à son origine ; la première, quand aucun ne colle.
     *
     * @param list<Task> $tasks
     *
     * @return array{?Task, ?Trigger}
     */
    private function placeOf(CallRecord $call, array $tasks): array
    {
        $found = null;
        $best = null;
        $bestFit = 0;

        foreach ($tasks as $task) {
            if ((string) $task->purpose->value !== $call->purpose) {
                continue;
            }

            $found ??= $task;
            $trigger = $task->triggerOf($call->origin, $call->originCase, $call->originParent);
            $fit = null === $trigger ? 0 : $trigger->fit($call->origin, $call->originCase, $call->originParent);

            // Une horloge sans commande passe par le paquet lui-même, qui la fait passer.
            if (null === $trigger && RunTasksCommand::NAME === ($call->origin ?? $call->originParent) && null !== $this->book->runnerOf($task->name)) {
                $trigger = $task->clockTriggers()[0] ?? null;
                $fit = null === $trigger ? 0 : 1;
            }

            if ($fit > $bestFit) {
                [$found, $best, $bestFit] = [$task, $trigger, $fit];
            }
        }

        return [$found, $best];
    }

    private static function keyOf(Trigger $trigger): string
    {
        return TriggerKind::Event === $trigger->kind
            ? 'event:'.$trigger->event."\n".($trigger->case ?? '')
            : 'clock:'.($trigger->command ?? $trigger->cron ?? $trigger->every);
    }

    private function sentenceOf(Trigger $trigger): string
    {
        if (!$trigger->isClock()) {
            return (string) $trigger->sentence;
        }

        $when = $this->timing->describe($trigger);

        return null === $trigger->sentence ? $when : $when.' : '.$trigger->sentence;
    }

    /**
     * @return array<string, mixed>
     */
    private function triggerNode(Trigger $trigger, string $key): array
    {
        $clock = $trigger->isClock();
        $title = $clock ? $this->timing->describe($trigger) : trim((string) preg_replace('/\s*[,(:;].*$/u', '', (string) $trigger->sentence));
        $code = $clock ? ($trigger->command ?? RunTasksCommand::NAME) : self::shortName((string) $trigger->event).(null === $trigger->case ? '' : ' · '.$trigger->case);

        return [
            'key' => $key,
            'kind' => $clock ? 'clock' : 'event',
            'kind_label' => $trigger->kind->label(),
            'title' => self::upperFirst($title),
            'code' => $code,
            'full_code' => $clock ? trim(($trigger->command ?? RunTasksCommand::NAME).' '.($trigger->cron ?? $trigger->every ?? '')) : (string) $trigger->event.(null === $trigger->case ? '' : ' · '.$trigger->case),
            'declared' => true,
            'sentences' => [],
            'parents' => [],
            'tally' => self::tally(),
        ];
    }

    /**
     * Un nœud que seul le journal connaît : une origine qu'aucune tâche ne déclare, ou des appels
     * sans origine.
     *
     * @return array<string, mixed>
     */
    private function observedNode(CallRecord $call, string $key): array
    {
        [$kind, $label, $title, $code] = match ($key) {
            'before' => ['before', 'Origine inconnue', 'Avant que le journal ne la note', 'aucune origine'],
            'none' => ['none', 'Sans origine', 'Rien ne l\'a nommé', 'aucune origine'],
            default => ['origin', 'Non déclaré', self::shortName((string) $call->origin).(null === $call->originCase ? '' : ' · '.$call->originCase), self::kindOfOrigin((string) $call->origin)],
        };

        return [
            'key' => $key,
            'kind' => $kind,
            'kind_label' => $label,
            'title' => $title,
            'code' => $code,
            'full_code' => null === $call->origin ? $code : $call->origin.(null === $call->originCase ? '' : ' · '.$call->originCase),
            'declared' => false,
            'sentences' => [],
            'parents' => [],
            'tally' => self::tally(),
        ];
    }

    private static function kindOfOrigin(string $origin): string
    {
        return match (true) {
            str_contains($origin, '\\') => 'Un message',
            1 === preg_match('/^[a-z0-9_-]+(:[a-z0-9_-]+)+$/', $origin) => 'Une commande',
            1 === preg_match('/^[a-z0-9_.]+$/', $origin) => 'Une page',
            default => 'Un travail nommé',
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function taskNode(Task $task): array
    {
        return [
            'key' => $task->name,
            'title' => $task->title(),
            'about' => $task->about,
            'value' => (string) $task->purpose->value,
            'declared' => true,
            'models' => [],
            'tally' => self::tally(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function undeclaredTaskNode(string $purpose, string $key): array
    {
        return [
            'key' => $key,
            'title' => $this->names->name($purpose),
            'about' => null,
            'value' => $purpose,
            'declared' => false,
            'models' => [],
            'tally' => self::tally(),
        ];
    }

    /**
     * Les horloges d'abord, puis les événements, dans l'ordre des déclarations ; ensuite ce que
     * seul le journal connaît.
     *
     * @param array<string, array<string, mixed>> $nodes
     *
     * @return array<string, array<string, mixed>>
     */
    private static function ordered(array $nodes): array
    {
        $rank = ['clock' => 0, 'event' => 1, 'origin' => 2, 'none' => 3, 'before' => 4];
        $keys = array_keys($nodes);
        $position = array_flip($keys);
        usort($keys, static fn (string $a, string $b): int => [$rank[$nodes[$a]['kind']] ?? 9, $position[$a]] <=> [$rank[$nodes[$b]['kind']] ?? 9, $position[$b]]);

        return array_combine($keys, array_map(static fn (string $key): array => $nodes[$key], $keys));
    }

    /**
     * La place de chaque nœud : les déclencheurs à gauche, les tâches à droite ; la colonne la plus
     * courte se centre sur l'autre.
     *
     * @param list<string> $left
     * @param list<string> $right
     *
     * @return array{height: int, left: array<string, int>, right: array<string, int>}
     */
    private static function layout(array $left, array $right): array
    {
        $step = self::NODE_HEIGHT + self::GAP;
        $rows = max(\count($left), \count($right), 1);
        $height = self::PAD * 2 + $rows * $step - self::GAP;
        $place = static function (array $keys) use ($step, $rows): array {
            $offset = intdiv(($rows - \count($keys)) * $step, 2);
            $at = [];

            foreach (array_values($keys) as $index => $key) {
                $at[$key] = self::PAD + $offset + $index * $step;
            }

            return $at;
        };

        return ['height' => $height, 'left' => $place($left), 'right' => $place($right)];
    }

    /**
     * @param array<string, array<string, mixed>>                                          $triggers
     * @param array<string, array<string, mixed>>                                          $tasks
     * @param array<string, array{from: string, to: string, declared: bool, tally: Tally}> $links
     * @param array{height: int, left: array<string, int>, right: array<string, int>}      $layout
     *
     * @return array<string, mixed>
     */
    private function drawing(array $triggers, array $tasks, array $links, array $layout): array
    {
        $right = self::WIDTH - self::PAD - self::NODE_WIDTH;
        $nodes = [];

        foreach ($triggers as $key => $node) {
            $nodes[] = $this->drawnNode($node, 'trigger', self::PAD, $layout['left'][$key]);
        }

        foreach ($tasks as $key => $node) {
            $nodes[] = $this->drawnNode($node, 'task', $right, $layout['right'][$key]);
        }

        $drawn = [];
        $x1 = self::PAD + self::NODE_WIDTH;
        $x2 = $right;
        $middle = intdiv($x1 + $x2, 2);

        foreach ($links as $link) {
            if (!isset($layout['left'][$link['from']], $layout['right'][$link['to']])) {
                continue;
            }

            $y1 = $layout['left'][$link['from']] + intdiv(self::NODE_HEIGHT, 2);
            $y2 = $layout['right'][$link['to']] + intdiv(self::NODE_HEIGHT, 2);
            $calls = $link['tally']['calls'];

            $drawn[] = [
                'from' => self::idOf('trigger', $link['from']),
                'to' => self::idOf('task', $link['to']),
                'path' => \sprintf('M%d %d C%d %d, %d %d, %d %d', $x1, $y1, $middle, $y1, $middle, $y2, $x2, $y2),
                'width' => 0 === $calls ? 1.5 : round(1.5 + min(6.5, log(1 + $calls, 2) * 1.2), 1),
                'state' => match (true) {
                    !$link['declared'] => 'undeclared',
                    0 === $calls => 'idle',
                    default => 'seen',
                },
                'label' => self::countOf($link['tally']),
            ];
        }

        // Les liens vus se dessinent par-dessus ceux qui attendent.
        usort($drawn, static fn (array $a, array $b): int => ['idle' => 0, 'seen' => 1, 'undeclared' => 2][$a['state']] <=> ['idle' => 0, 'seen' => 1, 'undeclared' => 2][$b['state']]);

        return [
            'width' => self::WIDTH,
            'height' => $layout['height'],
            'node_width' => self::NODE_WIDTH,
            'node_height' => self::NODE_HEIGHT,
            'nodes' => $nodes,
            'links' => $drawn,
        ];
    }

    /**
     * @param array<string, mixed> $node
     *
     * @return array<string, mixed>
     */
    private function drawnNode(array $node, string $side, int $x, int $y): array
    {
        /** @var Tally $tally */
        $tally = $node['tally'];
        $title = (string) $node['title'];

        return [
            'id' => self::idOf($side, (string) $node['key']),
            'side' => $side,
            'kind' => $node['kind'] ?? 'task',
            'state' => match (true) {
                !$node['declared'] => 'undeclared',
                0 === $tally['calls'] => 'idle',
                default => 'seen',
            },
            'x' => $x,
            'y' => $y,
            'title' => mb_strlen($title) > self::TITLE_LENGTH ? rtrim(mb_substr($title, 0, self::TITLE_LENGTH - 1)).'…' : $title,
            'full_title' => $title,
            'line' => trim(($node['code'] ?? '').' · '.(0 === $tally['calls'] ? 'rien vu' : self::countOf($tally)), ' ·'),
        ];
    }

    /**
     * @param array<string, mixed>                                                         $node
     * @param array<string, array{from: string, to: string, declared: bool, tally: Tally}> $links
     * @param array<string, array<string, mixed>>                                          $tasks
     *
     * @return array<string, mixed>
     */
    private function triggerCard(array $node, array $links, array $tasks): array
    {
        /** @var Tally $tally */
        $tally = $node['tally'];
        /** @var array<string, int> $parents */
        $parents = $node['parents'];
        arsort($parents);
        $launched = [];

        foreach ($links as $link) {
            if ($link['from'] === $node['key'] && isset($tasks[$link['to']])) {
                $launched[] = ['id' => self::idOf('task', $link['to']), 'title' => $tasks[$link['to']]['title'], 'declared' => $link['declared'], 'count' => 0 === $link['tally']['calls'] ? null : self::countOf($link['tally'])];
            }
        }

        return [
            'id' => self::idOf('trigger', (string) $node['key']),
            'kind' => $node['kind'],
            'kind_label' => $node['kind_label'],
            'title' => $node['title'],
            'code' => $node['full_code'],
            'declared' => $node['declared'],
            'sentences' => $node['sentences'],
            'count' => 0 === $tally['calls'] ? null : self::countOf($tally),
            'parents' => array_map(static fn (string $name, int $count): array => ['name' => $name, 'calls' => $count], array_keys($parents), array_values($parents)),
            'tasks' => $launched,
        ];
    }

    /**
     * @param array<string, mixed>                                                         $node
     * @param array<string, array{from: string, to: string, declared: bool, tally: Tally}> $links
     * @param array<string, array<string, mixed>>                                          $triggers
     * @param array{offered?: array<string, true>, called?: array<string, int>}            $tools
     * @param ?Reads                                                                       $reads
     *
     * @return array<string, mixed>
     */
    private function taskCard(array $node, array $links, array $triggers, array $tools, ?array $reads): array
    {
        /** @var Tally $tally */
        $tally = $node['tally'];
        /** @var array<string, int> $models */
        $models = $node['models'];
        arsort($models);
        $called = $tools['called'] ?? [];
        arsort($called);
        $from = [];

        foreach ($links as $link) {
            if ($link['to'] === $node['key'] && isset($triggers[$link['from']])) {
                $from[] = ['id' => self::idOf('trigger', $link['from']), 'title' => $triggers[$link['from']]['title'], 'code' => $triggers[$link['from']]['code'], 'declared' => $link['declared'], 'count' => 0 === $link['tally']['calls'] ? null : self::countOf($link['tally'])];
            }
        }

        return [
            'id' => self::idOf('task', (string) $node['key']),
            'title' => $node['title'],
            'about' => $node['about'],
            'value' => $node['value'],
            'declared' => $node['declared'],
            'count' => 0 === $tally['calls'] ? null : self::countOf($tally),
            'failed' => $tally['failed'],
            'models' => array_map(static fn (string $model, int $count): array => ['name' => KnownModels::find($model)?->shortLabel() ?? $model, 'calls' => $count], array_keys($models), array_values($models)),
            'triggers' => $from,
            'tools_called' => array_map(static fn (string $name, int $count): array => ['name' => $name, 'calls' => $count], array_keys($called), array_values($called)),
            'tools_unused' => array_values(array_diff(array_keys($tools['offered'] ?? []), array_keys($called))),
            'reads' => null === $reads ? null : self::readsCard($reads),
        ];
    }

    /**
     * Ce qu'une tâche donne à lire, en moyenne par appel : chaque morceau, du plus gros au plus
     * petit, puis la part qu'aucun ne nomme.
     *
     * @param Reads $reads
     *
     * @return array<string, mixed>
     */
    private static function readsCard(array $reads): array
    {
        $calls = max(1, $reads['calls']);
        $total = $reads['described'] + $reads['undescribed'];
        $pieces = $reads['pieces'];
        uasort($pieces, static fn (array $one, array $other): int => intdiv($other['signs'], $other['calls']) <=> intdiv($one['signs'], $one['calls']));
        $shown = [];

        foreach ($pieces as $name => $piece) {
            $shown[] = [
                'name' => self::pieceLabel($name),
                'own' => str_starts_with($name, Brief::OWN),
                'signs' => self::signs(intdiv($piece['signs'], $piece['calls'])),
                'count' => null === $piece['count'] ? null : (int) round($piece['count'] / $piece['calls']),
                'share' => 0 === $total ? 0 : (int) round(100 * $piece['signs'] / $total),
                'present' => $piece['calls'] === $reads['calls'] ? null : \sprintf('dans %d %s sur %d', $piece['calls'], $piece['calls'] > 1 ? 'appels' : 'appel', $reads['calls']),
            ];
        }

        $share = 0 === $total ? 0.0 : $reads['undescribed'] / $total;

        return [
            'calls' => $reads['calls'],
            'silent' => $reads['silent'],
            'signs' => 0 === $reads['calls'] ? null : self::signs(intdiv($total, $calls)),
            'pieces' => $shown,
            'undescribed' => ['signs' => self::signs(intdiv($reads['undescribed'], $calls)), 'share' => (int) round(100 * $share), 'over' => $share >= self::UNDESCRIBED_SHARE],
        ];
    }

    /**
     * Qui lit quoi : chaque morceau, avec les tâches qui le lisent ; les plus partagés d'abord.
     *
     * @param array<string, Reads>                $reads
     * @param array<string, array<string, mixed>> $tasks
     *
     * @return list<array{name: string, own: bool, tasks: list<array{id: string, title: mixed, signs: string}>}>
     */
    private static function whoReadsWhat(array $reads, array $tasks): array
    {
        $readers = [];

        foreach ($reads as $key => $read) {
            foreach ($read['pieces'] as $name => $piece) {
                $readers[$name][] = ['id' => self::idOf('task', $key), 'title' => $tasks[$key]['title'] ?? $key, 'signs' => self::signs(intdiv($piece['signs'], $piece['calls']))];
            }
        }

        uksort($readers, static fn (string $one, string $other): int => [\count($readers[$other]), self::pieceLabel($one)] <=> [\count($readers[$one]), self::pieceLabel($other)]);

        return array_map(static fn (string $name, array $tasks): array => ['name' => self::pieceLabel($name), 'own' => str_starts_with($name, Brief::OWN), 'tasks' => $tasks], array_keys($readers), array_values($readers));
    }

    /**
     * @return Reads
     */
    private static function noReads(): array
    {
        return ['calls' => 0, 'silent' => 0, 'described' => 0, 'undescribed' => 0, 'pieces' => []];
    }

    /**
     * @param Reads $reads
     *
     * @return Reads
     */
    private static function read(array $reads, BriefReading $reading): array
    {
        ++$reads['calls'];
        $reads['described'] += $reading->described;
        $reads['undescribed'] += $reading->undescribed;

        foreach ($reading->pieces as $piece) {
            $kept = $reads['pieces'][$piece->name] ?? ['calls' => 0, 'signs' => 0, 'count' => null];
            $reads['pieces'][$piece->name] = [
                'calls' => $kept['calls'] + 1,
                'signs' => $kept['signs'] + $piece->signs,
                'count' => null === $piece->count ? $kept['count'] : ($kept['count'] ?? 0) + $piece->count,
            ];
        }

        return $reads;
    }

    /**
     * Le nom d'un morceau tel qu'il se lit : sans le début qui dit que Synapse l'a nommé.
     */
    private static function pieceLabel(string $name): string
    {
        return str_starts_with($name, Brief::OWN) ? substr($name, \strlen(Brief::OWN)) : $name;
    }

    private static function signs(int $signs): string
    {
        return number_format($signs, 0, ',', "\u{202F}").' '.($signs > 1 ? 'signes' : 'signe');
    }

    /**
     * Ce que le journal montre et que les déclarations n'expliquent pas.
     *
     * @param array<string, array<string, mixed>>                                          $triggers
     * @param array<string, array<string, mixed>>                                          $tasks
     * @param array<string, array{from: string, to: string, declared: bool, tally: Tally}> $links
     * @param array<string, Reads>                                                         $reads
     *
     * @return list<array{text: string, target: ?string}>
     */
    private function gaps(array $triggers, array $tasks, array $links, array $reads): array
    {
        $gaps = [];

        foreach ($tasks as $key => $node) {
            if (!$node['declared']) {
                /** @var Tally $tally */
                $tally = $node['tally'];
                $gaps[] = ['text' => \sprintf('L\'usage « %s » (%s) a fait %s sans qu\'aucune tâche ne le déclare.', $node['title'], $node['value'], self::countOf($tally)), 'target' => self::idOf('task', $key)];
            }
        }

        foreach ($links as $link) {
            $origin = $triggers[$link['from']] ?? null;

            if ($link['declared'] || null === $origin || 'origin' !== $origin['kind'] || !($tasks[$link['to']]['declared'] ?? false)) {
                continue;
            }

            $gaps[] = ['text' => \sprintf('« %s » a été lancée par « %s » (%s), qu\'aucun de ses déclencheurs ne nomme.', $tasks[$link['to']]['title'], $origin['full_code'], self::countOf($link['tally'])), 'target' => self::idOf('trigger', $link['from'])];
        }

        foreach ($reads as $key => $read) {
            $total = $read['described'] + $read['undescribed'];
            $title = $tasks[$key]['title'] ?? $key;

            if ($read['calls'] > 0 && $total > 0 && $read['undescribed'] / $total >= self::UNDESCRIBED_SHARE) {
                $gaps[] = ['text' => \sprintf('« %s » donne à lire %d %% de texte qu\'aucun morceau ne nomme (%s par appel en moyenne).', $title, (int) round(100 * $read['undescribed'] / $total), self::signs(intdiv($read['undescribed'], $read['calls']))), 'target' => self::idOf('task', $key)];
            }

            if ($read['silent'] > 0) {
                $gaps[] = ['text' => \sprintf('« %s » a fait %d %s sans rien nommer de ce %s donne%s à lire.', $title, $read['silent'], $read['silent'] > 1 ? 'appels' : 'appel', $read['silent'] > 1 ? 'qu\'ils' : 'qu\'il', $read['silent'] > 1 ? 'nt' : ''), 'target' => self::idOf('task', $key)];
            }
        }

        if (isset($triggers['none'])) {
            /** @var Tally $tally */
            $tally = $triggers['none']['tally'];
            $gaps[] = ['text' => \sprintf('%d %s sans origine (%s) : %s hors d\'une commande, d\'un message ou d\'une page, sans nom posé par l\'application.', $tally['calls'], $tally['calls'] > 1 ? 'appels' : 'appel', self::money($tally['spent']), $tally['calls'] > 1 ? 'partis' : 'parti'), 'target' => self::idOf('trigger', 'none')];
        }

        return $gaps;
    }

    /**
     * Un identifiant de page stable pour un nœud, quel que soit son nom.
     */
    private static function idOf(string $side, string $key): string
    {
        return 'carte-'.$side.'-'.substr(hash('xxh3', $key), 0, 12);
    }

    /**
     * La fin d'un nom de classe, ou le nom entier.
     */
    private static function shortName(string $name): string
    {
        $last = strrpos($name, '\\');

        return false === $last ? $name : substr($name, $last + 1);
    }

    private static function upperFirst(string $text): string
    {
        return '' === $text ? $text : mb_strtoupper(mb_substr($text, 0, 1)).mb_substr($text, 1);
    }

    /**
     * @return Tally
     */
    private static function tally(): array
    {
        return ['calls' => 0, 'failed' => 0, 'passes' => [], 'spent' => []];
    }

    /**
     * @param Tally $tally
     *
     * @return Tally
     */
    private static function add(array $tally, CallRecord $call): array
    {
        ++$tally['calls'];
        $tally['failed'] += Outcome::Answered === $call->outcome ? 0 : 1;
        $tally['passes'][$call->run ?? $call->id] = true;
        $tally['spent'][] = $call->referenceCost();

        return $tally;
    }

    /**
     * « 12 passages, 31 appels, 0,42 USD » ; « 1 appel, 0,01 USD » quand chaque passage n'en fait qu'un.
     *
     * @param Tally $tally
     */
    private static function countOf(array $tally): string
    {
        $passes = \count($tally['passes']);
        $calls = $tally['calls'];
        $count = $passes === $calls
            ? \sprintf('%d %s', $calls, $calls > 1 ? 'appels' : 'appel')
            : \sprintf('%d %s, %d appels', $passes, $passes > 1 ? 'passages' : 'passage', $calls);

        return $count.', '.self::money($tally['spent']);
    }

    /**
     * @param list<Money> $spent
     */
    private static function money(array $spent): string
    {
        return DailyReport::money(DailyReport::total($spent));
    }
}
