<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Editing;

/**
 * Ce que le catalogue écrit à la place de l'application, au moment d'enregistrer des réglages : la
 * famille et les prix d'un modèle connu, quand le document ne les dit pas. Ce qu'il dit l'emporte
 * toujours, même une liste de prix vide.
 *
 * Un prix ne se prend au catalogue que s'il est sûr : le modèle est servi depuis la région, dans la
 * famille et par la plateforme de ce prix, et ce prix vaut pour tous ses appels. Sinon il reste à
 * écrire, et {@see self::adviceOnPrices()} dit pourquoi.
 */
final class CatalogDefaults
{
    /**
     * @param array<string, mixed> $document des réglages, tels qu'un écran ou un fichier les donne
     *
     * @return array<string, mixed>
     */
    public static function complete(array $document): array
    {
        if (!\is_array($document['models'] ?? null)) {
            return $document;
        }

        foreach ($document['models'] as $name => $model) {
            if (\is_array($model)) {
                $document['models'][$name] = self::missing((string) $name, $model) + $model;
            }
        }

        return $document;
    }

    /**
     * Ce que {@see self::complete()} prend au catalogue pour ce document, une phrase par modèle.
     *
     * @param array<string, mixed> $document
     *
     * @return list<string>
     */
    public static function told(array $document): array
    {
        $told = [];

        foreach (\is_array($document['models'] ?? null) ? $document['models'] : [] as $name => $model) {
            $missing = \is_array($model) ? self::missing((string) $name, $model) : [];
            $parts = isset($missing['family']) ? [\sprintf('famille %s', $missing['family'])] : [];

            foreach ($missing['prices'] ?? [] as $price) {
                $parts[] = \sprintf('%s %s l\'envoi et %s %2$s la réponse par million de tokens', $price['input'], $price['currency'], $price['output']);

                if (isset($price['search'])) {
                    $parts[] = \sprintf('%s %s les mille recherches sur internet', $price['search'], $price['currency']);
                }
            }

            if ([] !== $parts) {
                $told[] = \sprintf('« %s », pris au catalogue : %s.', $name, implode(', ', $parts));
            }
        }

        return $told;
    }

    /**
     * Pourquoi un modèle du catalogue se retrouve sans prix, et quoi écrire ; vide pour un modèle
     * que le catalogue ne connaît pas.
     *
     * @param array<array-key, mixed> $model
     */
    public static function adviceOnPrices(string $name, array $model): string
    {
        $known = self::known($name, $model);

        if (null === $known) {
            return '';
        }

        $doubt = self::doubt($known, $model);

        return null === $doubt
            ? ' Le catalogue connaît son prix : retirer la ligne « prices » suffit à le prendre.'
            : \sprintf(' %s Écrire sous « prices » le prix que le fournisseur facture : since, currency, input, output, et cache_read s\'il en a un.', $doubt);
    }

    /**
     * Ce que coûtent mille recherches sur internet faites par ce modèle de texte, d'après le
     * catalogue, quand son prix en vigueur les compte à zéro ; nul s'il les compte, si tout ce que
     * fait ce modèle est compté à zéro (un forfait déjà payé), ou si le catalogue ne sait pas.
     *
     * @param array<array-key, mixed> $model
     */
    public static function searchLeftOut(string $name, array $model, \DateTimeImmutable $today): ?string
    {
        $day = $today->format('Y-m-d');
        $inForce = static function (array $prices) use ($day): ?array {
            $begun = array_filter($prices, static fn (mixed $price): bool => \is_array($price) && \is_string($price['since'] ?? null) && $price['since'] <= $day);
            usort($begun, static fn (array $one, array $other): int => $other['since'] <=> $one['since']);

            return $begun[0] ?? null;
        };
        $own = $inForce(\is_array($model['prices'] ?? null) ? $model['prices'] : []);
        $known = self::known($name, $model);
        $listed = KnownModel::TEXT === $known?->kind ? $inForce($known->datedPrices()) : null;

        $free = null !== $own && 0.0 === array_sum(array_map(static fn (string $part): float => (float) ($own[$part] ?? 0.0), ['input', 'output', 'cache_read', 'cache_write', 'thinking']));

        if (null === $own || $free || ($own['search'] ?? 0.0) > 0 || ($listed['search'] ?? 0.0) <= 0) {
            return null;
        }

        return \sprintf('%s %s', $listed['search'], $listed['currency']);
    }

    /**
     * @param array<array-key, mixed> $model
     *
     * @return array{family?: string, prices?: non-empty-list<array{currency: string, since: string, input: float, output: float, cache_read?: float, cache_write?: float, search?: float}>}
     */
    private static function missing(string $name, array $model): array
    {
        $known = self::known($name, $model);
        $missing = [];

        if (null !== $known && null === ($model['family'] ?? null)) {
            $missing['family'] = $known->family;
        }

        if (null !== $known && null === ($model['prices'] ?? null) && null === self::doubt($known, $model)) {
            $missing['prices'] = $known->datedPrices();
        }

        return $missing;
    }

    /**
     * @param array<array-key, mixed> $model
     */
    private static function known(string $name, array $model): ?KnownModel
    {
        return KnownModels::find(\is_string($model['model'] ?? null) && '' !== $model['model'] ? $model['model'] : $name);
    }

    /**
     * Ce qui empêche de compter ce modèle au prix du catalogue ; nul quand ce prix est sûr.
     *
     * @param array<array-key, mixed> $model
     */
    private static function doubt(KnownModel $known, array $model): ?string
    {
        $region = $model['region'] ?? null;

        return match (true) {
            null !== $known->platform && $known->platform !== ($model['platform'] ?? null) => \sprintf('Le catalogue ne connaît son prix que par la plateforme « %s ».', $known->platform),
            $known->family !== ($model['family'] ?? $known->family) => \sprintf('Le catalogue ne connaît son prix que dans la famille « %s ».', $known->family),
            null === $region => \sprintf('Le catalogue connaît son prix depuis la région « %s » seulement, et ces réglages ne disent pas la leur (« region »).', $known->region),
            $known->region !== $region => \sprintf('Le catalogue connaît son prix depuis la région « %s » seulement, et une autre peut coûter plus cher.', $known->region),
            !$known->settled => \sprintf('Le prix du catalogue ne vaut pas pour tous ses appels. %s', $known->note),
            default => null,
        };
    }
}
