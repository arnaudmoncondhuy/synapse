<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Editing;

use ArnaudMoncondhuy\Synapse\Currency;
use ArnaudMoncondhuy\Synapse\DataZone;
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

    /** Combien de jours avant son retrait un modèle se signale. */
    public const int RETIREMENT_NOTICE_DAYS = 30;

    /**
     * @param array<string, mixed>  $document  les réglages, tels que leur schéma les a normalisés
     * @param class-string<Purpose> $purposes  l'énumération des usages de l'application
     * @param list<string>          $platforms les plateformes que l'application a branchées
     * @param list<string>          $regional  celles d'entre elles qui appellent chaque modèle dans sa région
     * @param ?\DateTimeImmutable   $today     le jour du jugement ; nul : les retraits ne se jugent pas
     *
     * @return list<string>
     */
    public static function of(array $document, string $purposes, array $platforms, array $regional = [], ?\DateTimeImmutable $today = null): array
    {
        $faults = [];

        /** @var array<string, array{model: string, fallbacks?: list<string>, thinking: ?string}> $roles */
        $roles = $document['roles'];
        /** @var array<string, array{platform: string, family: string, region: ?string, retires?: ?string, prices: list<array{since: string, currency: string}>}> $models */
        $models = $document['models'];

        foreach ($purposes::cases() as $case) {
            $role = $case->role()->value;

            if (!isset($roles[$role])) {
                $faults[] = \sprintf('L\'usage « %s » demande le rôle « %s », qu\'aucun modèle ne tient.', $case->value, $role);
            }
        }

        foreach ($roles as $role => $settings) {
            $chain = self::chain($settings);

            foreach (array_unique($chain) as $name) {
                if (!isset($models[$name])) {
                    $faults[] = \sprintf('Le rôle « %s » nomme le modèle « %s », qui n\'est pas déclaré.', $role, $name);
                }
            }

            if (\count(array_unique($chain)) !== \count($chain)) {
                $faults[] = \sprintf('Le rôle « %s » nomme deux fois le même modèle parmi ses replis.', $role);
            }
        }

        $faults = [...$faults, ...self::zoneFaults($document, $purposes, $roles, $models)];

        if (null !== $today) {
            $faults = [...$faults, ...self::retiredRoleFaults($purposes, $roles, $models, $today)];
        }

        $reference = Currency::from((string) $document['currency']);
        /** @var array<string, float> $rates */
        $rates = $document['exchange_rates'];

        foreach ($models as $name => $model) {
            if (!\in_array($model['platform'], $platforms, true)) {
                $faults[] = \sprintf('Le modèle « %s » passe par la plateforme « %s », que l\'application n\'a pas branchée (branchées : %s).', $name, $model['platform'], [] === $platforms ? 'aucune' : implode(', ', $platforms));
            }

            if (\in_array($model['platform'], $regional, true) && null === $model['region']) {
                $faults[] = \sprintf('Le modèle « %s » passe par la plateforme régionale « %s » sans dire sa région : « eu », « global »…', $name, $model['platform']);
            }

            $retires = $model['retires'] ?? null;

            if (null !== $retires && false === \DateTimeImmutable::createFromFormat('!Y-m-d', $retires)) {
                $faults[] = \sprintf('Le modèle « %s » est retiré le « %s », qui n\'est pas une date AAAA-MM-JJ.', $name, $retires);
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
     * Ce qui mérite d'être su sans empêcher les réglages de servir : un modèle bientôt retiré, ou
     * déjà retiré alors que ses replis tiennent encore le rôle.
     *
     * @param array<string, mixed> $document
     *
     * @return list<string>
     */
    public static function warnings(array $document, \DateTimeImmutable $today): array
    {
        /** @var array<string, array{model: string, fallbacks?: list<string>}> $roles */
        $roles = $document['roles'];
        /** @var array<string, array{retires?: ?string}> $models */
        $models = $document['models'];
        $used = array_unique(array_merge(...array_values(array_map(self::chain(...), $roles))));
        $notice = $today->modify(\sprintf('+%d days', self::RETIREMENT_NOTICE_DAYS));
        $warnings = [];

        foreach ($used as $name) {
            $retires = self::retirement($models[$name] ?? []);

            if (null === $retires) {
                continue;
            }

            if ($today >= $retires) {
                $warnings[] = \sprintf('Le modèle « %s » est retiré depuis le %s : ses replis le remplacent. Le retirer des réglages.', $name, $retires->format('Y-m-d'));
            } elseif ($notice >= $retires) {
                $warnings[] = \sprintf('Le modèle « %s » sera retiré le %s : prévoir son remplaçant.', $name, $retires->format('Y-m-d'));
            }
        }

        return $warnings;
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

    /**
     * @param array{model: string, fallbacks?: list<string>} $role
     *
     * @return list<string>
     */
    private static function chain(array $role): array
    {
        return [$role['model'], ...$role['fallbacks'] ?? []];
    }

    /**
     * @param array{retires?: ?string} $model
     */
    private static function retirement(array $model): ?\DateTimeImmutable
    {
        $retires = $model['retires'] ?? null;

        return null === $retires ? null : (\DateTimeImmutable::createFromFormat('!Y-m-d', $retires) ?: null);
    }

    /**
     * Un modèle qu'un usage peut atteindre, même en repli, sort de la zone de cet usage.
     *
     * @param array<string, mixed>                                          $document
     * @param class-string<Purpose>                                         $purposes
     * @param array<string, array{model: string, fallbacks?: list<string>}> $roles
     * @param array<string, array{region: ?string}>                         $models
     *
     * @return list<string>
     */
    private static function zoneFaults(array $document, string $purposes, array $roles, array $models): array
    {
        /** @var array{default: string, purposes: array<string, string>} $zones */
        $zones = $document['zones'] ?? ['default' => DataZone::Europe->value, 'purposes' => []];
        $values = array_map(static fn (Purpose $case): string => (string) $case->value, $purposes::cases());
        $faults = [];

        foreach (array_keys($zones['purposes']) as $value) {
            if (!\in_array((string) $value, $values, true)) {
                $faults[] = \sprintf('Une zone vise l\'usage « %s », que l\'application ne déclare pas.', $value);
            }
        }

        foreach ($purposes::cases() as $case) {
            $zone = DataZone::from($zones['purposes'][(string) $case->value] ?? $zones['default']);
            $role = $case->role()->value;

            foreach (isset($roles[$role]) ? self::chain($roles[$role]) : [] as $name) {
                if (isset($models[$name]) && !$zone->allows($models[$name]['region'])) {
                    $faults[] = \sprintf(
                        'L\'usage « %s » garde ses données en Europe, et le modèle « %s » de son rôle « %s » est servi depuis %s. Choisir une région européenne (« eu », « europe-… »), ou autoriser cet usage sous zones.purposes.',
                        $case->value,
                        $name,
                        $role,
                        null === $models[$name]['region'] ? 'une région non dite' : '« '.$models[$name]['region'].' »',
                    );
                }
            }
        }

        return $faults;
    }

    /**
     * Un usage dont tous les modèles sont retirés ne peut plus partir.
     *
     * @param class-string<Purpose>                                         $purposes
     * @param array<string, array{model: string, fallbacks?: list<string>}> $roles
     * @param array<string, array{retires?: ?string}>                       $models
     *
     * @return list<string>
     */
    private static function retiredRoleFaults(string $purposes, array $roles, array $models, \DateTimeImmutable $today): array
    {
        $faults = [];

        foreach (array_unique(array_map(static fn (Purpose $case): string => $case->role()->value, $purposes::cases())) as $role) {
            if (!isset($roles[$role])) {
                continue;
            }

            $live = array_filter(self::chain($roles[$role]), static function (string $name) use ($models, $today): bool {
                $retires = self::retirement($models[$name] ?? []);

                return null === $retires || $today < $retires;
            });

            if ([] === $live) {
                $faults[] = \sprintf('Tous les modèles du rôle « %s » sont retirés par leur fournisseur : en nommer un qui sert encore.', $role);
            }
        }

        return $faults;
    }
}
