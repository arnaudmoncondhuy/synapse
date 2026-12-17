<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Editing;

use ArnaudMoncondhuy\Synapse\Currency;
use ArnaudMoncondhuy\Synapse\Purpose;

/**
 * Ce qui, dans des réglages, laisserait un appel partir sans modèle, sans prix ou sans taux pour
 * le compter.
 *
 * Toutes les fautes sont relevées d'un coup, pour qu'une seule lecture suffise à les corriger.
 */
final class SettingsFaults
{
    public const int PURPOSE_MAX_LENGTH = 64;

    /**
     * @param array<string, mixed>  $document  les réglages, tels que leur schéma les a normalisés
     * @param class-string<Purpose> $purposes  l'énumération des usages de l'application
     * @param list<string>          $platforms les plateformes que l'application a branchées
     *
     * @return list<string>
     */
    public static function of(array $document, string $purposes, array $platforms): array
    {
        $faults = [];

        /** @var array<string, array{model: string, thinking: ?string}> $roles */
        $roles = $document['roles'];
        /** @var array<string, array{platform: string, family: string, region: ?string, prices: list<array{since: string, currency: string}>}> $models */
        $models = $document['models'];

        foreach ($purposes::cases() as $case) {
            $role = $case->role()->value;

            if (!isset($roles[$role])) {
                $faults[] = \sprintf('L\'usage « %s » demande le rôle « %s », qu\'aucun modèle ne tient.', $case->value, $role);
            }
        }

        foreach ($roles as $role => $settings) {
            if (!isset($models[$settings['model']])) {
                $faults[] = \sprintf('Le rôle « %s » nomme le modèle « %s », qui n\'est pas déclaré.', $role, $settings['model']);
            }
        }

        $reference = Currency::from((string) $document['currency']);
        /** @var array<string, float> $rates */
        $rates = $document['exchange_rates'];

        foreach ($models as $name => $model) {
            if (!\in_array($model['platform'], $platforms, true)) {
                $faults[] = \sprintf('Le modèle « %s » passe par la plateforme « %s », que l\'application n\'a pas branchée (branchées : %s).', $name, $model['platform'], [] === $platforms ? 'aucune' : implode(', ', $platforms));
            }

            if ([] === $model['prices']) {
                $faults[] = \sprintf('Le modèle « %s » n\'a aucun prix : chacun de ses appels serait compté à zéro.', $name);
            }

            $since = [];

            foreach ($model['prices'] as $price) {
                $currency = Currency::from($price['currency']);

                if ($currency !== $reference && !isset($rates[$currency->value])) {
                    $faults[] = \sprintf('Le modèle « %s » est payé en %s, et aucun taux ne ramène cette monnaie en %s.', $name, $currency->value, $reference->value);
                }

                if (false === \DateTimeImmutable::createFromFormat('!Y-m-d', $price['since'])) {
                    $faults[] = \sprintf('Un prix du modèle « %s » commence le « %s », qui n\'est pas une date AAAA-MM-JJ.', $name, $price['since']);
                } elseif (\in_array($price['since'], $since, true)) {
                    $faults[] = \sprintf('Deux prix du modèle « %s » commencent le %s.', $name, $price['since']);
                }

                $since[] = $price['since'];
            }
        }

        $values = array_map(static fn (Purpose $case): string => (string) $case->value, $purposes::cases());

        /** @var array<string, float> $ceilings */
        $ceilings = $document['ceilings']['purposes'];

        foreach (array_keys($ceilings) as $value) {
            if (!\in_array((string) $value, $values, true)) {
                $faults[] = \sprintf('Un plafond vise l\'usage « %s », que l\'application ne déclare pas.', $value);
            }
        }

        return $faults;
    }

    /**
     * Ce qui empêche une classe de servir d'énumération des usages.
     *
     * @return list<string>
     */
    public static function ofPurposes(mixed $class): array
    {
        if (!\is_string($class) || !enum_exists($class)) {
            return [\sprintf('synapse.purposes doit nommer l\'énumération des usages de l\'application ; « %s » n\'en est pas une.', \is_string($class) ? $class : get_debug_type($class))];
        }

        if (!is_subclass_of($class, Purpose::class)) {
            return [\sprintf('L\'énumération %s doit implémenter %s.', $class, Purpose::class)];
        }

        $faults = [];

        foreach ($class::cases() as $case) {
            if (!\is_string($case->value)) {
                $faults[] = \sprintf('L\'usage %s::%s doit avoir une valeur en texte : c\'est son nom dans le journal.', $class, $case->name);
            } elseif (\strlen($case->value) > self::PURPOSE_MAX_LENGTH) {
                $faults[] = \sprintf('L\'usage « %s » dépasse %d caractères.', $case->value, self::PURPOSE_MAX_LENGTH);
            }
        }

        return $faults;
    }
}
