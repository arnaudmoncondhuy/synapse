<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Editing;

use ArnaudMoncondhuy\Synapse\SettingsVersion;

/**
 * Ce qu'un fichier de réglages apporte à la version en cours sans rien y écraser : une application
 * qui livre un préréglage, un modèle, une tâche ou un secours neuf les fait arriver en production,
 * et ce qui a été réglé à l'écran reste tel quel.
 *
 * Une clé du fichier s'ajoute quand la version en cours ne l'a pas, ou la laisse nulle, et
 * qu'aucune version passée ne lui a donné de valeur : ce qu'on a retiré à la main ne revient pas.
 * Une valeur déjà là ne change jamais, sauf la liste des secours d'un préréglage ou d'une tâche, qui
 * s'allonge quand le fichier garde le même modèle, commence par les mêmes secours, et que seules des
 * importations ont changé cette liste jusqu'ici ({@see self::byHand()}).
 */
final class MissingSettings
{
    /** Le début de la note d'une version créée par cet ajout. */
    public const string NOTE = 'Ajout de ce qui manquait';

    /** Le début de l'auteur d'une version enregistrée par la console : une importation. */
    public const string IMPORT_AUTHOR = 'console:';

    /**
     * @param array<string, mixed>  $file    les réglages du fichier, tels qu'il les écrit
     * @param array<string, mixed>  $current le document de la version en cours
     * @param list<SettingsVersion> $history les versions, la plus récente d'abord, celle en cours comprise
     *
     * @return array{document: array<string, mixed>, added: list<string>} le document complété, et le chemin de chaque ajout
     */
    public static function merge(array $file, array $current, array $history): array
    {
        $added = [];
        $versions = array_reverse($history);
        // La clé absente veut dire que toutes sont actives : chaque protection se regarde par son nom.
        $current['protections'] ??= [];
        $document = self::walk(SettingsSchema::withoutActiveProtections($file), $current, [], $versions, $added);

        if ([] === $document['protections']) {
            unset($document['protections']);
        }

        return ['document' => $document, 'added' => $added];
    }

    /**
     * Une version faite à la main, à l'écran ou par un autre chemin qu'une importation de la
     * console.
     */
    public static function byHand(SettingsVersion $version): bool
    {
        return !str_starts_with($version->author, self::IMPORT_AUTHOR);
    }

    /**
     * @param array<array-key, mixed> $file
     * @param array<array-key, mixed> $current
     * @param list<string>            $path
     * @param list<SettingsVersion>   $versions la plus ancienne d'abord
     * @param list<string>            $added
     *
     * @return array<array-key, mixed>
     */
    private static function walk(array $file, array $current, array $path, array $versions, array &$added): array
    {
        foreach ($file as $key => $value) {
            $at = [...$path, (string) $key];
            $here = $current[$key] ?? null;

            if (null === $here) {
                if (null !== $value && !self::everSet($at, $versions)) {
                    $current[$key] = $value;
                    $added[] = implode('.', $at);
                }

                continue;
            }

            if (!\is_array($value) || !\is_array($here)) {
                continue;
            }

            if ('fallbacks' === $key && array_is_list($value)) {
                if (self::extends($file, $current, $value, $here, $at, $versions)) {
                    $current[$key] = $value;
                    $added[] = implode('.', $at);
                }

                continue;
            }

            if ([] !== $value && !array_is_list($value) && ([] === $here || !array_is_list($here))) {
                $current[$key] = self::walk($value, $here, $at, $versions, $added);
            }
        }

        return $current;
    }

    /**
     * Si la liste des secours du fichier prolonge celle en cours, pour le même modèle, sans que
     * personne ne l'ait changée à la main.
     *
     * @param array<array-key, mixed> $file
     * @param array<array-key, mixed> $current
     * @param list<mixed>             $wanted
     * @param array<array-key, mixed> $kept
     * @param list<string>            $at
     * @param list<SettingsVersion>   $versions
     */
    private static function extends(array $file, array $current, array $wanted, array $kept, array $at, array $versions): bool
    {
        if (!array_is_list($kept) || \count($wanted) <= \count($kept) || \array_slice($wanted, 0, \count($kept)) !== $kept) {
            return false;
        }

        if (($file['model'] ?? null) !== ($current['model'] ?? null)) {
            return false;
        }

        $before = [];

        foreach ($versions as $version) {
            $value = self::valueAt($version->document, $at) ?? [];

            if ($value !== $before && self::byHand($version)) {
                return false;
            }

            $before = $value;
        }

        return true;
    }

    /**
     * Si une version passée a donné une valeur à ce chemin.
     *
     * @param list<string>          $at
     * @param list<SettingsVersion> $versions
     */
    private static function everSet(array $at, array $versions): bool
    {
        foreach ($versions as $version) {
            if (null !== self::valueAt($version->document, $at)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<array-key, mixed> $document
     * @param list<string>            $at
     */
    private static function valueAt(array $document, array $at): mixed
    {
        $node = $document;

        foreach ($at as $key) {
            if (!\is_array($node) || !\array_key_exists($key, $node)) {
                return null;
            }

            $node = $node[$key];
        }

        return $node;
    }
}
