<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Web;

use ArnaudMoncondhuy\Synapse\ModelRoute;
use ArnaudMoncondhuy\Synapse\NeedsAbilities;
use ArnaudMoncondhuy\Synapse\Purpose;
use ArnaudMoncondhuy\Synapse\Settings;
use ArnaudMoncondhuy\Synapse\Stage;

/**
 * Qui suit quoi, dans l'onglet « Modèles » : chaque tâche et chaque étage rangés sous le niveau dont
 * ils prennent le modèle, le secours et la réflexion, et, à part, ceux qui s'en écartent.
 *
 * Une tâche, ou un étage, se désigne par sa clé : « usage », ou « usage/étage ».
 *
 * @internal
 */
final readonly class ModelChoices
{
    private Settings $settings;

    /**
     * @param array<string, mixed> $document le document de réglages en vigueur, complet
     * @param list<Purpose>        $purposes
     */
    public function __construct(
        private array $document,
        private array $purposes,
    ) {
        $this->settings = Settings::fromDocument($document);
    }

    /**
     * @param string $opened la clé que la page montre à part pour la régler, même si elle suit son niveau
     *
     * @return array{
     *     followed: array<string, list<array{purpose: string, stage: ?string}>>,
     *     apart: list<array{key: string, purpose: string, stage: ?string, level: ?string, own: bool, opened: bool, model: ?string, thinking: ?string, fallbacks: list<string>, planned_model: ?string, planned_fallbacks: list<string>, planned_thinking: ?string, only_thinking: bool, same: bool, needs: list<string>}>,
     *     free: list<array{key: string, purpose: string, stage: ?string, level: ?string}>
     * }
     */
    public function view(string $opened = ''): array
    {
        $followed = $apart = $free = [];

        foreach ($this->purposes as $purpose) {
            foreach ([null, ...Stage::of($purpose)] as $stage) {
                $row = $this->row($purpose, $stage);
                $key = $row['key'];
                $where = ['purpose' => $row['purpose'], 'stage' => $row['stage']];
                $chosen = $key === $opened;

                if ($row['own'] || $chosen || (!$row['follows'] && !$row['covered'])) {
                    unset($row['follows'], $row['covered']);
                    $apart[] = $row + ['opened' => $chosen];

                    continue;
                }

                $free[] = ['key' => $key, 'level' => $row['level']] + $where;

                if (!$row['covered'] && null !== $row['level']) {
                    $followed[$row['level']][] = $where;
                }
            }
        }

        return ['followed' => $followed, 'apart' => $apart, 'free' => $free];
    }

    /**
     * Ce que les réglages disent de cette tâche ou de cet étage en propre, sans ce qui est vide.
     *
     * @return array<string, mixed>
     */
    private function own(string $purpose, ?string $stage): array
    {
        $entry = $this->entry('purposes', $purpose);

        if (null !== $stage) {
            $stages = \is_array($entry['stages'] ?? null) ? $entry['stages'] : [];
            $entry = \is_array($stages[$stage] ?? null) ? $stages[$stage] : [];
        }

        return array_filter(
            array_intersect_key($entry, array_flip(['model', 'fallbacks', 'thinking', 'preset', 'role'])),
            static fn (mixed $value): bool => !\in_array($value, [null, '', []], true),
        );
    }

    /**
     * @return array{key: string, purpose: string, stage: ?string, level: ?string, own: bool, follows: bool, covered: bool, model: ?string, thinking: ?string, fallbacks: list<string>, planned_model: ?string, planned_fallbacks: list<string>, planned_thinking: ?string, only_thinking: bool, same: bool, needs: list<string>}
     */
    private function row(Purpose $purpose, ?Stage $stage): array
    {
        $value = (string) $purpose->value;
        $name = $stage?->name;
        $own = $this->own($value, $name);
        $planned = [] === $own ? $this->settings : $this->without($value, $name);
        $level = $planned->presetOf($purpose, $name) ?? $planned->startingPresetOf($purpose, $name)?->value;
        $route = $this->settings->routeFor($purpose, $name);
        $plannedRoute = $planned->routeFor($purpose, $name);
        $task = $this->settings->routeFor($purpose);
        $left = $this->without($value, $name, ['model', 'fallbacks']);
        $leftLevel = $left->presetOf($purpose, $name) ?? $left->startingPresetOf($purpose, $name)?->value;
        $served = $this->settings->presetOf($purpose, $name) ?? $this->settings->startingPresetOf($purpose, $name)?->value;
        $fallbacks = $this->fallbacks(match (true) {
            isset($own['model']) => $own,
            null !== $served => $this->level($served),
            default => $this->entry('purposes', $value),
        });
        $asLevel = null !== $level && self::nameOf($route) === ($this->level($level)['model'] ?? null) && $fallbacks === $this->fallbacks($this->level($level));
        $taskLevel = $this->settings->presetOf($purpose) ?? $this->settings->startingPresetOf($purpose)?->value;

        return [
            'key' => null === $name ? $value : $value.'/'.$name,
            'purpose' => $value,
            'stage' => $name,
            'level' => $level,
            'own' => [] !== $own,
            'follows' => null !== $level && $this->thinkingOf($level) === $plannedRoute?->thinking?->value,
            'covered' => null !== $stage && $level === $taskLevel && $route?->name === $task?->name && $route?->thinking === $task?->thinking,
            'model' => self::nameOf($route),
            'thinking' => $route?->thinking?->value,
            'fallbacks' => $fallbacks,
            'planned_model' => self::nameOf($left->routeFor($purpose, $name)),
            'planned_fallbacks' => $this->fallbacks(null === $leftLevel ? $this->entry('purposes', $value) : $this->level($leftLevel)),
            'planned_thinking' => $this->without($value, $name, ['thinking'])->routeFor($purpose, $name)?->thinking?->value,
            'only_thinking' => $asLevel && $route?->thinking?->value !== $this->thinkingOf((string) $level),
            'same' => $asLevel && $route?->thinking === $plannedRoute?->thinking,
            'needs' => $purpose instanceof NeedsAbilities ? array_values(array_unique($purpose->needs())) : [],
        ];
    }

    /**
     * Les réglages sans ce que cette tâche, ou cet étage, a en propre.
     *
     * @param list<string> $keys
     */
    private function without(string $purpose, ?string $stage, array $keys = ['model', 'fallbacks', 'thinking', 'preset', 'role']): Settings
    {
        $document = $this->document;
        $empty = array_map(static fn (string $key): ?array => 'fallbacks' === $key ? [] : null, array_combine($keys, $keys));
        $entry = $this->entry('purposes', $purpose);

        if ([] === $entry) {
            return $this->settings;
        }

        if (null === $stage) {
            unset($empty['role']);
            $document['purposes'][$purpose] = $empty + $entry;
        } else {
            $stages = \is_array($entry['stages'] ?? null) ? $entry['stages'] : [];

            if (!\is_array($stages[$stage] ?? null)) {
                return $this->settings;
            }

            $document['purposes'][$purpose]['stages'][$stage] = $empty + $stages[$stage];
        }

        return Settings::fromDocument($document);
    }

    private function thinkingOf(string $level): ?string
    {
        $thinking = $this->level($level)['thinking'] ?? null;

        return \is_string($thinking) && '' !== $thinking ? $thinking : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function level(string $name): array
    {
        return $this->entry('presets', $name) ?: $this->entry('roles', $name);
    }

    /**
     * @return array<string, mixed>
     */
    private function entry(string $part, string $name): array
    {
        $entries = \is_array($this->document[$part] ?? null) ? $this->document[$part] : [];

        /** @var array<string, mixed> $entry */
        $entry = \is_array($entries[$name] ?? null) ? $entries[$name] : [];

        return $entry;
    }

    /**
     * @param array<string, mixed> $entry
     *
     * @return list<string>
     */
    private function fallbacks(array $entry): array
    {
        return array_values(array_filter(\is_array($entry['fallbacks'] ?? null) ? $entry['fallbacks'] : [], \is_string(...)));
    }

    private static function nameOf(?ModelRoute $route): ?string
    {
        return match (true) {
            null === $route => null,
            '' === $route->name => $route->model,
            default => $route->name,
        };
    }
}
