<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Editing;

use ArnaudMoncondhuy\Synapse\NeedsAbilities;
use ArnaudMoncondhuy\Synapse\PresetPurpose;
use ArnaudMoncondhuy\Synapse\Purpose;
use ArnaudMoncondhuy\Synapse\Stage;

/**
 * Ce qu'un modèle de secours ne sait pas faire alors que le modèle qu'il remplace le sait, ou qu'une
 * tâche servie par ce préréglage en a besoin, d'après le catalogue du paquet. Un modèle absent du
 * catalogue, ou dont les compétences n'y sont pas écrites, ne se juge pas.
 *
 * Ce n'est qu'un avertissement : la porte ne change rien, elle saute déjà le secours qui ne sait
 * pas remplir les besoins d'une tâche.
 */
final class FallbackGaps
{
    /**
     * Pour chaque préréglage, chaque secours qui manque de quelque chose, avec ce qui lui manque.
     *
     * @param array<string, mixed>  $document les réglages, tels que leur schéma les a normalisés
     * @param class-string<Purpose> $purposes
     *
     * @return array<string, array<string, list<string>>> par préréglage, puis par secours, les phrases
     */
    public static function of(array $document, string $purposes): array
    {
        /** @var array<string, array{model?: ?string}> $models */
        $models = \is_array($document['models'] ?? null) ? $document['models'] : [];
        $chains = self::chains($document);
        $users = self::users($document, $purposes, $chains);
        $gaps = [];

        foreach ($chains as $preset => $chain) {
            $main = self::abilities($chain[0], $models);

            foreach (\array_slice($chain, 1) as $fallback) {
                $own = self::abilities($fallback, $models);

                if (null === $own) {
                    continue;
                }

                $said = [];

                foreach (null === $main ? [] : array_diff($main, $own) as $ability) {
                    $said[] = \sprintf('%s, ce que fait « %s »', self::lacks($ability), $chain[0]);
                }

                foreach ($users[$preset] ?? [] as $purpose => $needs) {
                    foreach (array_diff($needs, $own, null === $main ? [] : $main) as $need) {
                        $said[] = \sprintf('%s, dont la tâche « %s » a besoin', self::lacks($need), $purpose);
                    }
                }

                if ([] !== $said) {
                    $gaps[$preset][$fallback] = $said;
                }
            }
        }

        return $gaps;
    }

    /**
     * Les mêmes manques, chacun en une phrase.
     *
     * @param array<string, mixed>  $document
     * @param class-string<Purpose> $purposes
     *
     * @return list<string>
     */
    public static function warnings(array $document, string $purposes): array
    {
        $warnings = [];

        foreach (self::of($document, $purposes) as $preset => $fallbacks) {
            foreach ($fallbacks as $fallback => $said) {
                $warnings[] = \sprintf('Le modèle de secours « %s » du préréglage « %s » %s.', $fallback, $preset, implode(' ; ', $said));
            }
        }

        return $warnings;
    }

    /**
     * La compétence niée : « ne lit pas les PDF », « n'écoute pas l'audio ».
     */
    public static function lacks(string $ability): string
    {
        $label = KnownModel::ABILITIES[$ability] ?? $ability;
        [$verb, $rest] = array_pad(explode(' ', $label, 2), 2, '');

        return trim((1 === preg_match('/^[aeiouéèêh]/u', $verb) ? 'n\''.$verb : 'ne '.$verb).' pas '.$rest);
    }

    /**
     * Les chaînes des préréglages, de départ et de l'application, qui ont au moins un secours.
     *
     * @param array<string, mixed> $document
     *
     * @return array<string, non-empty-list<string>>
     */
    private static function chains(array $document): array
    {
        $chains = [];

        foreach ([$document['roles'] ?? [], $document['presets'] ?? []] as $set) {
            foreach (\is_array($set) ? $set : [] as $name => $preset) {
                if (!\is_array($preset) || !\is_string($preset['model'] ?? null) || [] === ($preset['fallbacks'] ?? [])) {
                    continue;
                }

                $chains[(string) $name] = [$preset['model'], ...array_values(array_filter(\is_array($preset['fallbacks']) ? $preset['fallbacks'] : [], \is_string(...)))];
            }
        }

        return $chains;
    }

    /**
     * Les besoins des tâches que chaque préréglage sert, par préréglage puis par tâche : une tâche
     * qui a son propre modèle ne compte pas, un étage compte pour le préréglage qui le sert.
     *
     * @param array<string, mixed>                  $document
     * @param class-string<Purpose>                 $purposes
     * @param array<string, non-empty-list<string>> $chains
     *
     * @return array<string, array<string, list<string>>>
     */
    private static function users(array $document, string $purposes, array $chains): array
    {
        $own = \is_array($document['purposes'] ?? null) ? $document['purposes'] : [];
        $users = [];

        foreach ($purposes::cases() as $case) {
            if (!$case instanceof NeedsAbilities || [] === $case->needs()) {
                continue;
            }

            $mine = \is_array($own[(string) $case->value] ?? null) ? $own[(string) $case->value] : [];

            if (\is_string($mine['model'] ?? null) && '' !== $mine['model']) {
                continue;
            }

            $set = \is_string($mine['preset'] ?? null) && '' !== $mine['preset'] ? $mine['preset'] : ($case instanceof PresetPurpose ? $case->preset() : null);
            $presets = [null !== $set && isset($chains[$set]) ? $set : $case->role()->value];

            foreach (Stage::of($case) as $stage) {
                $at = \is_array($mine['stages'][$stage->name] ?? null) ? $mine['stages'][$stage->name] : [];
                $presets[] = match (true) {
                    \is_string($at['model'] ?? null) && '' !== $at['model'] => null,
                    \is_string($at['preset'] ?? null) && '' !== $at['preset'] => $at['preset'],
                    \is_string($at['role'] ?? null) && '' !== $at['role'] => $at['role'],
                    null !== $stage->preset && isset($chains[$stage->preset]) => $stage->preset,
                    default => $stage->role?->value,
                };
            }

            foreach (array_unique(array_filter($presets, static fn (?string $preset): bool => null !== $preset)) as $preset) {
                $users[$preset][(string) $case->value] = array_values(array_unique($case->needs()));
            }
        }

        return $users;
    }

    /**
     * Ce que le catalogue dit que ce modèle sait faire ; nul quand il ne le dit pas.
     *
     * @param array<string, array{model?: ?string}> $models
     *
     * @return list<string>|null
     */
    private static function abilities(string $name, array $models): ?array
    {
        $id = \is_string($models[$name]['model'] ?? null) && '' !== $models[$name]['model'] ? $models[$name]['model'] : $name;
        $known = KnownModels::find($id);

        return null === $known || [] === $known->abilities ? null : $known->abilities;
    }
}
