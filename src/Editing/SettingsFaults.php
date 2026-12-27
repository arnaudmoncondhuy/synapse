<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Editing;

use ArnaudMoncondhuy\Synapse\Currency;
use ArnaudMoncondhuy\Synapse\DataZone;
use ArnaudMoncondhuy\Synapse\Family;
use ArnaudMoncondhuy\Synapse\NeedsAbilities;
use ArnaudMoncondhuy\Synapse\Pace;
use ArnaudMoncondhuy\Synapse\PresetPurpose;
use ArnaudMoncondhuy\Synapse\Protection;
use ArnaudMoncondhuy\Synapse\Purpose;
use ArnaudMoncondhuy\Synapse\QuotaRetry;
use ArnaudMoncondhuy\Synapse\Role;
use ArnaudMoncondhuy\Synapse\Stage;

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
     * @param array<string, mixed>  $document    les réglages, tels que leur schéma les a normalisés
     * @param class-string<Purpose> $purposes    l'énumération des usages de l'application
     * @param list<string>          $platforms   les plateformes que l'application a branchées
     * @param list<string>          $regional    celles d'entre elles qui appellent chaque modèle dans sa région
     * @param ?\DateTimeImmutable   $today       le jour du jugement ; nul : les retraits ne se jugent pas
     * @param list<string>          $protections les protections que l'application déclare, par leur nom
     *
     * @return list<string>
     */
    public static function of(array $document, string $purposes, array $platforms, array $regional = [], ?\DateTimeImmutable $today = null, array $protections = []): array
    {
        /** @var array<string, array{model: string, fallbacks?: list<string>, thinking: ?string}> $builtIn */
        $builtIn = $document['roles'];
        /** @var array<string, array{label: string, model: string, fallbacks?: list<string>, thinking: ?string}> $presets */
        $presets = $document['presets'] ?? [];
        /** @var array<string, array{platform: string, family: string, region: ?string, retires?: ?string, prices: list<array{since: string, currency: string}>, model?: ?string}> $models */
        $models = $document['models'];
        $faults = self::presetFaults($presets, $models);
        $roles = $builtIn + array_diff_key($presets, array_flip(array_map(static fn (Role $role): string => $role->value, Role::cases())));

        /** @var array<string, array{preset?: ?string, model: ?string, fallbacks: list<string>, thinking: ?string, stages?: array<string, array{role: ?string, preset?: ?string, model: ?string, fallbacks: list<string>, thinking: ?string}>}> $own */
        $own = $document['purposes'] ?? [];

        foreach ($own as $value => $settings) {
            $preset = $settings['preset'] ?? null;

            if (\is_string($preset) && '' !== $preset && !isset($presets[$preset])) {
                $faults[] = \sprintf('L\'usage « %s » nomme le préréglage « %s », que les réglages ne déclarent pas sous presets.', $value, $preset);
            }

            foreach ($settings['stages'] ?? [] as $stage => $at) {
                $preset = $at['preset'] ?? null;

                if (\is_string($preset) && '' !== $preset && !isset($presets[$preset])) {
                    $faults[] = \sprintf('L\'étage « %s » de l\'usage « %s » nomme le préréglage « %s », que les réglages ne déclarent pas sous presets.', $stage, $value, $preset);
                }
            }
        }

        foreach ($purposes::cases() as $case) {
            $role = self::presetOf($case, $own, $presets) ?? $case->role()->value;

            if (!isset($roles[$role]) && null === self::ownModel($own, $case)) {
                $faults[] = \sprintf('L\'usage « %s » demande le préréglage « %s », qu\'aucun modèle ne tient.', $case->value, $role);
            }
        }

        /** @var array<string, array{label: string, role: string, quick?: ?string}> $paces */
        $paces = $document['paces'] ?? [];

        foreach ($paces as $key => $pace) {
            if (null !== ($pace['quick'] ?? null) && !isset($roles[$pace['quick']])) {
                $faults[] = \sprintf('Le passage rapide de l\'allure « %s » demande le préréglage « %s », qu\'aucun modèle ne tient.', $key, $pace['quick']);
            }
        }

        foreach ($document['purposes'] ?? [] as $value => $settings) {
            if (\is_array($settings) && \is_string($settings['quick'] ?? null) && !isset($roles[$settings['quick']])) {
                $faults[] = \sprintf('Le passage rapide de l\'usage « %s » demande le préréglage « %s », qu\'aucun modèle ne tient.', $value, $settings['quick']);
            }
        }

        foreach ($document['purposes'] ?? [] as $value => $settings) {
            $retry = \is_array($settings) ? $settings['quota_retry'] ?? null : null;

            if (\is_array($retry) && isset($retry['seconds'], $retry['longest']) && $retry['longest'] < $retry['seconds']) {
                $faults[] = \sprintf('L\'usage « %s » attend %s s avant un nouvel essai quand le quota est atteint, mais %s s au plus en tout : il ne réessaierait jamais.', $value, $retry['seconds'], $retry['longest']);
            }
        }

        foreach ($paces as $key => $pace) {
            if (\strlen((string) $key) > Pace::KEY_LENGTH) {
                $faults[] = \sprintf('La clé de l\'allure « %s » compte plus de %d octets.', $key, Pace::KEY_LENGTH);
            }

            if (!isset($roles[$pace['role']])) {
                $faults[] = \sprintf('L\'allure « %s » demande le préréglage « %s », qu\'aucun modèle ne tient.', $key, $pace['role']);
            }
        }

        foreach ($roles as $role => $settings) {
            $chain = self::chain($settings);

            foreach (array_unique($chain) as $name) {
                if (!isset($models[$name])) {
                    $faults[] = \sprintf('Le préréglage « %s » nomme le modèle « %s », qui n\'est pas déclaré.', $role, $name);
                }
            }

            if (\count(array_unique($chain)) !== \count($chain)) {
                $faults[] = \sprintf('Le préréglage « %s » nomme deux fois le même modèle parmi ses replis.', $role);
            }
        }

        $faults = [...$faults, ...self::embeddingFaults($purposes, $roles, $own, $models)];
        $faults = [...$faults, ...self::purposeFaults($purposes, $own, $models)];
        $faults = [...$faults, ...self::stageFaults($purposes, $roles, $own, $models)];
        $faults = [...$faults, ...self::zoneFaults($document, $purposes, $roles, $models)];

        if (null !== $today) {
            $faults = [...$faults, ...self::retiredRoleFaults($purposes, $roles, $models, $today, $own)];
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

            if (\in_array($model['platform'], $regional, true) && null !== $model['region'] && 1 !== preg_match('/^[a-z]+(?:-[a-z]+\d+)?$/iD', $model['region'])) {
                $faults[] = \sprintf('Le modèle « %s » donne une région qui n\'en est pas une : elle s\'écrit comme « eu », « global » ou « europe-west4 ».', $name);
            }

            $retires = $model['retires'] ?? null;

            if (null !== $retires && false === \DateTimeImmutable::createFromFormat('!Y-m-d', $retires)) {
                $faults[] = \sprintf('Le modèle « %s » est retiré le « %s », qui n\'est pas une date AAAA-MM-JJ.', $name, $retires);
            }

            if ([] === $model['prices']) {
                $faults[] = \sprintf('Le modèle « %s » n\'a aucun prix : chacun de ses appels serait compté à zéro.%s', $name, CatalogDefaults::adviceOnPrices((string) $name, $model));
            } elseif (null !== $today && min(array_column($model['prices'], 'since')) > $today->format('Y-m-d')) {
                $faults[] = \sprintf('Le modèle « %s » n\'a aucun prix en vigueur aujourd\'hui : le premier commence le %s, et chacun de ses appels serait compté à zéro d\'ici là. Écrire aussi le prix d\'aujourd\'hui, ou attendre ce jour pour enregistrer le modèle.', $name, min(array_column($model['prices'], 'since')));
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

        $accounts = $document['ceilings']['accounts']['purposes'] ?? [];

        foreach (\is_array($accounts) ? array_keys($accounts) : [] as $value) {
            if (!\in_array((string) $value, $values, true)) {
                $faults[] = \sprintf('Un plafond par personne vise l\'usage « %s », que l\'application ne déclare pas.', $value);
            }
        }

        return [...$faults, ...self::reserveFaults($document, $purposes), ...self::protectionFaults($document, $protections)];
    }

    /**
     * Les réglages ne nomment que des protections du paquet ou de l'application.
     *
     * @param array<string, mixed> $document
     * @param list<string>         $own
     *
     * @return list<string>
     */
    private static function protectionFaults(array $document, array $own): array
    {
        $known = [...array_map(static fn (Protection $protection): string => $protection->value, Protection::cases()), ...$own];
        $named = \is_array($document['protections'] ?? null) ? array_map(strval(...), array_keys($document['protections'])) : [];

        return array_values(array_map(
            static fn (string $name): string => \sprintf('Les réglages nomment la protection « %s », que ni le paquet ni l\'application ne déclarent (connues : %s).', $name, implode(', ', $known)),
            array_diff($named, $known),
        ));
    }

    /**
     * La réserve tient dans le plafond du jour et ne vise que des usages et des étages que
     * l'application déclare.
     *
     * @param array<string, mixed>  $document
     * @param class-string<Purpose> $purposes
     *
     * @return list<string>
     */
    private static function reserveFaults(array $document, string $purposes): array
    {
        $reserve = $document['ceilings']['reserve'] ?? null;

        if (!\is_array($reserve)) {
            return [];
        }

        $faults = [];
        $daily = $document['ceilings']['daily'] ?? null;
        $amount = $reserve['amount'] ?? 0.0;

        if (null === $daily) {
            $faults[] = 'La réserve ne sert que sous un plafond du jour : en fixer un, ou retirer la réserve.';
        } elseif (\is_float($daily) && \is_float($amount) && $amount > $daily) {
            $faults[] = \sprintf('La réserve (%s) dépasse le plafond du jour (%s).', $amount, $daily);
        }

        foreach (\is_array($reserve['purposes'] ?? null) ? $reserve['purposes'] : [] as $value) {
            if (null === $purposes::tryFrom((string) $value)) {
                $faults[] = \sprintf('La réserve vise l\'usage « %s », que l\'application ne déclare pas.', $value);
            }
        }

        foreach (\is_array($reserve['stages'] ?? null) ? $reserve['stages'] : [] as $value => $stages) {
            $case = $purposes::tryFrom((string) $value);

            if (null === $case) {
                $faults[] = \sprintf('La réserve vise l\'usage « %s », que l\'application ne déclare pas.', $value);

                continue;
            }

            $declared = array_map(static fn (Stage $stage): string => $stage->name, Stage::of($case));

            foreach (\is_array($stages) ? $stages : [] as $stage) {
                if (!\in_array((string) $stage, $declared, true)) {
                    $faults[] = \sprintf('La réserve vise l\'étage « %s » de l\'usage « %s », qu\'il ne déclare pas.', $stage, $value);
                }
            }
        }

        return $faults;
    }

    /**
     * Ce qui mérite d'être su sans empêcher les réglages de servir : un modèle bientôt retiré, ou
     * déjà retiré alors que ses replis tiennent encore le rôle ; un quota atteint qui ne se
     * redemande jamais tant qu'une personne attend.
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
        /** @var array<string, array{model: ?string, fallbacks: list<string>, quota_retry?: ?array{times: int, seconds: float, longest: ?float}, stages?: array<string, array{model: ?string, fallbacks: list<string>}>}> $own */
        $own = $document['purposes'] ?? [];
        $chains = [...array_values(array_map(self::chain(...), $roles)), ...array_values(array_map(self::chain(...), array_filter($own, static fn (array $purpose): bool => null !== $purpose['model'])))];

        foreach ($own as $purpose) {
            foreach ($purpose['stages'] ?? [] as $stage) {
                if (null !== $stage['model'] && '' !== $stage['model']) {
                    $chains[] = self::chain($stage);
                }
            }
        }
        $used = array_unique(array_merge(...$chains));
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

        $leftOut = array_filter(array_combine($used, array_map(static fn (string $name): ?string => CatalogDefaults::searchLeftOut($name, $models[$name] ?? [], $today), $used)));

        if ([] !== $leftOut) {
            $warnings[] = \sprintf('Les recherches sur internet de %s se comptent à zéro : si une tâche en fait, sa dépense peut être annoncée trop basse. Entre parenthèses, le prix de mille recherches au catalogue, à écrire sous « search » dans le prix en vigueur ; zéro reste juste tant que les recherches offertes par le fournisseur suffisent.', implode(', ', array_map(static fn (string $name, string $price): string => \sprintf('« %s » (%s)', $name, $price), array_keys($leftOut), $leftOut)));
        }

        foreach ($own as $value => $purpose) {
            $retry = $purpose['quota_retry'] ?? null;

            if (null !== $retry && null === $retry['longest'] && $retry['seconds'] > QuotaRetry::WATCHED) {
                $warnings[] = \sprintf('L\'usage « %s » attend %s s avant un nouvel essai quand le quota est atteint, mais %s s au plus quand une personne attend la réponse : il ne réessaie alors jamais, seulement pour un travail de fond. Écrire longest, ou une pause plus courte.', $value, $retry['seconds'], QuotaRetry::WATCHED);
            }
        }

        return $warnings;
    }

    /**
     * Les efforts de réflexion que les réglages demandent à des modèles dont la famille n'en règle
     * aucun : ces modèles servent quand même, sans ce réglage.
     *
     * @param array<string, mixed>  $document les réglages, tels que leur schéma les a normalisés
     * @param class-string<Purpose> $purposes
     *
     * @return list<string>
     */
    public static function thinkingWarnings(array $document, string $purposes): array
    {
        /** @var array<string, array{model: string, fallbacks?: list<string>, thinking: ?string}> $roles */
        $roles = $document['roles'] + ($document['presets'] ?? []);
        /** @var array<string, array{model: ?string, fallbacks: list<string>, thinking: ?string, stages?: array<string, array{role: ?string, preset?: ?string, model: ?string, fallbacks: list<string>, thinking: ?string}>}> $own */
        $own = $document['purposes'] ?? [];
        /** @var array<string, array{family: string}> $models */
        $models = $document['models'];
        $asked = [];

        foreach ($roles as $role => $preset) {
            if (null !== $preset['thinking']) {
                $asked[\sprintf('Le préréglage « %s »', $role)] = self::chain($preset);
            }
        }

        foreach ($purposes::cases() as $case) {
            $mine = $own[(string) $case->value] ?? null;

            if (null !== ($mine['thinking'] ?? null)) {
                $asked[\sprintf('La tâche « %s »', $case->value)] = self::chainOf($case, $roles, $own);
            }

            foreach (self::stageChainsOf($case, $roles, $own) as $stage => $chain) {
                if (null !== ($mine['stages'][$stage]['thinking'] ?? null)) {
                    $asked[\sprintf('L\'étage « %s » de la tâche « %s »', $stage, $case->value)] = $chain;
                }
            }
        }

        $warnings = [];

        foreach ($asked as $who => $chain) {
            $deaf = array_values(array_unique(array_filter($chain, static fn (string $name): bool => false === Family::tryFrom($models[$name]['family'] ?? '')?->setsThinking())));

            if ([] === $deaf) {
                continue;
            }

            $last = array_pop($deaf);
            $warnings[] = [] === $deaf
                ? \sprintf('%s demande un effort de réflexion que le modèle « %s » ne sait pas régler : il répond sans ce réglage.', $who, $last)
                : \sprintf('%s demande un effort de réflexion que les modèles « %s » et « %s » ne savent pas régler : ils répondent sans ce réglage.', $who, implode(' », « ', $deaf), $last);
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

            if ($case instanceof NeedsAbilities) {
                foreach (array_diff($case->needs(), array_keys(KnownModel::ABILITIES)) as $unknown) {
                    $faults[] = \sprintf('L\'usage %s::%s a besoin de « %s », que le catalogue ne connaît pas : %s.', $class, $case->name, $unknown, implode(', ', array_keys(KnownModel::ABILITIES)));
                }
            }

            $names = array_map(static fn (Stage $stage): string => $stage->name, Stage::of($case));

            foreach (array_unique(array_diff_assoc($names, array_unique($names))) as $twice) {
                $faults[] = \sprintf('L\'usage %s::%s déclare deux étages « %s ».', $class, $case->name, $twice);
            }
        }

        return $faults;
    }

    /**
     * @param array{model: ?string, fallbacks?: list<string>} $role
     *
     * @return list<string>
     */
    private static function chain(array $role): array
    {
        return [(string) $role['model'], ...$role['fallbacks'] ?? []];
    }

    /**
     * Le modèle propre à cet usage, s'il en a un.
     *
     * @param array<string, array{model: ?string}> $own
     */
    private static function ownModel(array $own, Purpose $case): ?string
    {
        $model = $own[(string) $case->value]['model'] ?? null;

        return null === $model || '' === $model ? null : $model;
    }

    /**
     * Le niveau « empreintes », et une tâche de ce niveau qui nomme son propre modèle, ne nomment que
     * des modèles d'empreintes du catalogue : un autre ne rendrait pas d'empreintes.
     *
     * @param class-string<Purpose>                                         $purposes
     * @param array<string, array{model: string, fallbacks?: list<string>}> $roles
     * @param array<string, array{model: ?string, fallbacks: list<string>}> $own
     * @param array<string, array{model?: ?string}>                         $models
     *
     * @return list<string>
     */
    private static function embeddingFaults(string $purposes, array $roles, array $own, array $models): array
    {
        $chains = isset($roles[Role::Embedding->value]) ? ['le préréglage « empreintes »' => self::chain($roles[Role::Embedding->value])] : [];

        foreach ($purposes::cases() as $case) {
            if (Role::Embedding === $case->role() && null !== self::ownModel($own, $case)) {
                $chains[\sprintf('la tâche « %s »', $case->value)] = self::chain($own[(string) $case->value]);
            }
        }

        $faults = [];

        foreach ($chains as $who => $chain) {
            foreach (array_unique($chain) as $name) {
                if (!isset($models[$name])) {
                    continue;
                }

                $id = \is_string($models[$name]['model'] ?? null) && '' !== $models[$name]['model'] ? $models[$name]['model'] : $name;

                if (KnownModel::EMBEDDING !== KnownModels::find($id)?->kind) {
                    $faults[] = \sprintf('Pour %s, le modèle « %s » n\'est pas un modèle d\'empreintes du catalogue : il ne rendrait pas d\'empreintes.', $who, $name);
                }
            }
        }

        return $faults;
    }

    /**
     * Les modèles qu'un appel de cet usage peut essayer, dans l'ordre : les siens, ou ceux de son
     * rôle.
     *
     * @param array<string, array{model: string, fallbacks?: list<string>}> $roles
     * @param array<string, array{model: ?string, fallbacks: list<string>}> $own
     *
     * @return list<string>
     */
    private static function chainOf(Purpose $case, array $roles, array $own): array
    {
        if (null !== self::ownModel($own, $case)) {
            return self::chain($own[(string) $case->value]);
        }

        $role = self::presetOf($case, $own, $roles) ?? $case->role()->value;

        return isset($roles[$role]) ? self::chain($roles[$role]) : [];
    }

    /**
     * Le préréglage de l'application qui sert cet usage : celui des réglages, sinon celui du code,
     * quand il est déclaré.
     *
     * @param array<array-key, mixed> $own
     * @param array<array-key, mixed> $presets
     */
    private static function presetOf(Purpose $case, array $own, array $presets): ?string
    {
        $set = \is_array($own[(string) $case->value] ?? null) ? ($own[(string) $case->value]['preset'] ?? null) : null;
        $preset = \is_string($set) && '' !== $set ? $set : ($case instanceof PresetPurpose ? $case->preset() : null);

        return null !== $preset && isset($presets[$preset]) && null === Role::tryFrom($preset) ? $preset : null;
    }

    /**
     * Un préréglage de l'application a un nom à lui, et ne nomme que des modèles de texte déclarés.
     *
     * @param array<string, array{label: string, model: string, fallbacks?: list<string>}> $presets
     * @param array<string, array{model?: ?string}>                                        $models
     *
     * @return list<string>
     */
    private static function presetFaults(array $presets, array $models): array
    {
        $faults = [];

        foreach ($presets as $name => $preset) {
            if (null !== Role::tryFrom((string) $name)) {
                $faults[] = \sprintf('Le préréglage « %s » porte le nom d\'un préréglage de départ : en choisir un autre.', $name);

                continue;
            }

            if (1 !== preg_match('/^[a-z0-9][a-z0-9_.-]{0,31}$/', (string) $name)) {
                $faults[] = \sprintf('Le nom du préréglage « %s » s\'écrit en minuscules, chiffres, points, tirets ou soulignés, 32 signes au plus.', $name);
            }

            $chain = self::chain($preset);

            foreach (array_unique($chain) as $model) {
                if (!isset($models[$model])) {
                    $faults[] = \sprintf('Le préréglage « %s » nomme le modèle « %s », qui n\'est pas déclaré.', $name, $model);

                    continue;
                }

                $id = \is_string($models[$model]['model'] ?? null) && '' !== $models[$model]['model'] ? $models[$model]['model'] : $model;
                $kind = KnownModels::find($id)?->kind;

                if (null !== $kind && KnownModel::TEXT !== $kind) {
                    $faults[] = \sprintf('Le préréglage « %s » nomme le modèle « %s », qui ne rend pas de texte.', $name, $model);
                }
            }

            if (\count(array_unique($chain)) !== \count($chain)) {
                $faults[] = \sprintf('Le préréglage « %s » nomme deux fois le même modèle parmi ses replis.', $name);
            }
        }

        return $faults;
    }

    /**
     * Ce qu'un usage règle pour lui-même doit viser un usage déclaré et des modèles déclarés.
     *
     * @param class-string<Purpose>                                         $purposes
     * @param array<string, array{model: ?string, fallbacks: list<string>}> $own
     * @param array<string, mixed>                                          $models
     *
     * @return list<string>
     */
    private static function purposeFaults(string $purposes, array $own, array $models): array
    {
        $values = array_map(static fn (Purpose $case): string => (string) $case->value, $purposes::cases());
        $faults = [];

        foreach ($own as $value => $settings) {
            if (!\in_array((string) $value, $values, true)) {
                $faults[] = \sprintf('Des réglages visent l\'usage « %s », que l\'application ne déclare pas.', $value);
            }

            if (null === $settings['model'] || '' === $settings['model']) {
                if ([] !== $settings['fallbacks']) {
                    $faults[] = \sprintf('L\'usage « %s » nomme des replis sans nommer son modèle.', $value);
                }

                continue;
            }

            $chain = self::chain($settings);

            foreach (array_unique($chain) as $name) {
                if (!isset($models[$name])) {
                    $faults[] = \sprintf('L\'usage « %s » nomme le modèle « %s », qui n\'est pas déclaré.', $value, $name);
                }
            }

            if (\count(array_unique($chain)) !== \count($chain)) {
                $faults[] = \sprintf('L\'usage « %s » nomme deux fois le même modèle parmi ses replis.', $value);
            }
        }

        return $faults;
    }

    /**
     * Les modèles qu'un appel de chaque étage de cet usage peut essayer, dans l'ordre, par le nom de
     * l'étage : les siens, sinon ceux de son niveau, sinon ceux de l'usage.
     *
     * @param array<string, array{model: string, fallbacks?: list<string>}>                                                                                                          $roles
     * @param array<string, array{model: ?string, fallbacks: list<string>, stages?: array<string, array{role: ?string, preset?: ?string, model: ?string, fallbacks: list<string>}>}> $own
     *
     * @return array<string, list<string>>
     */
    private static function stageChainsOf(Purpose $case, array $roles, array $own): array
    {
        $chains = [];

        foreach (Stage::of($case) as $stage) {
            $set = $own[(string) $case->value]['stages'][$stage->name] ?? null;
            $code = null !== $stage->preset && isset($roles[$stage->preset]) ? $stage->preset : $stage->role?->value;
            $role = \is_string($set['preset'] ?? null) && isset($roles[$set['preset']]) ? $set['preset'] : (\is_string($set['role'] ?? null) ? $set['role'] : $code);

            $chains[$stage->name] = match (true) {
                null !== ($set['model'] ?? null) && '' !== $set['model'] => self::chain($set),
                null !== $role => isset($roles[$role]) ? self::chain($roles[$role]) : [],
                default => self::chainOf($case, $roles, $own),
            };
        }

        return $chains;
    }

    /**
     * Ce qu'un étage règle doit viser un étage déclaré, un niveau tenu et des modèles déclarés ;
     * chaque étage doit trouver un modèle.
     *
     * @param class-string<Purpose>                                                                                                                                                                     $purposes
     * @param array<string, array{model: string, fallbacks?: list<string>}>                                                                                                                             $roles
     * @param array<string, array{model: ?string, fallbacks: list<string>, stages?: array<string, array{role: ?string, preset?: ?string, model: ?string, fallbacks: list<string>, thinking: ?string}>}> $own
     * @param array<string, mixed>                                                                                                                                                                      $models
     *
     * @return list<string>
     */
    private static function stageFaults(string $purposes, array $roles, array $own, array $models): array
    {
        $faults = [];

        foreach ($own as $value => $settings) {
            $case = $purposes::tryFrom((string) $value);

            foreach ($settings['stages'] ?? [] as $name => $stage) {
                $declared = null === $case ? [] : array_map(static fn (Stage $declared): string => $declared->name, Stage::of($case));

                if (null !== $case && !\in_array((string) $name, $declared, true)) {
                    $faults[] = \sprintf('Des réglages visent l\'étage « %s » de l\'usage « %s », qu\'il ne déclare pas.', $name, $value);
                }

                if (null === $stage['model'] || '' === $stage['model']) {
                    if ([] !== $stage['fallbacks']) {
                        $faults[] = \sprintf('L\'étage « %s » de l\'usage « %s » nomme des replis sans nommer son modèle.', $name, $value);
                    }

                    continue;
                }

                $chain = self::chain($stage);

                foreach (array_unique($chain) as $model) {
                    if (!isset($models[$model])) {
                        $faults[] = \sprintf('L\'étage « %s » de l\'usage « %s » nomme le modèle « %s », qui n\'est pas déclaré.', $name, $value, $model);
                    }
                }

                if (\count(array_unique($chain)) !== \count($chain)) {
                    $faults[] = \sprintf('L\'étage « %s » de l\'usage « %s » nomme deux fois le même modèle parmi ses replis.', $name, $value);
                }
            }
        }

        foreach ($purposes::cases() as $case) {
            foreach (Stage::of($case) as $stage) {
                $set = $own[(string) $case->value]['stages'][$stage->name] ?? null;
                $code = null !== $stage->preset && isset($roles[$stage->preset]) ? null : $stage->role?->value;
                $role = \is_string($set['preset'] ?? null) && '' !== $set['preset'] ? null : (\is_string($set['role'] ?? null) ? $set['role'] : $code);

                if (null !== $role && !isset($roles[$role]) && (null === ($set['model'] ?? null) || '' === $set['model'])) {
                    $faults[] = \sprintf('L\'étage « %s » de l\'usage « %s » demande le préréglage « %s », qu\'aucun modèle ne tient.', $stage->name, $case->value, $role);
                }
            }
        }

        return $faults;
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

        /** @var array<string, array{model: ?string, fallbacks: list<string>}> $own */
        $own = $document['purposes'] ?? [];

        foreach ($purposes::cases() as $case) {
            $zone = DataZone::from($zones['purposes'][(string) $case->value] ?? $zones['default']);
            $role = self::presetOf($case, $own, $roles) ?? $case->role()->value;
            $owner = null === self::ownModel($own, $case) ? \sprintf('de son préréglage « %s »', $role) : 'qu\'il nomme';

            $chains = [$owner => self::chainOf($case, $roles, $own)];

            foreach (self::stageChainsOf($case, $roles, $own) as $stage => $chain) {
                $chains[\sprintf('de l\'étage « %s » de l\'usage « %s »', $stage, $case->value)] = $chain;
            }

            $said = [];

            foreach ($chains as $by => $chain) {
                foreach ($chain as $name) {
                    if (isset($models[$name]) && !$zone->allows($models[$name]['region']) && !isset($said[$name])) {
                        $said[$name] = true;
                        $faults[] = \sprintf(
                            'L\'usage « %s » garde ses données en Europe, et le modèle « %s » %s est servi depuis %s. Choisir une région européenne (« eu », « europe-… »), ou autoriser cet usage sous zones.purposes.',
                            $case->value,
                            $name,
                            $by,
                            null === $models[$name]['region'] ? 'une région non dite' : '« '.$models[$name]['region'].' »',
                        );
                    }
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
     * @param array<string, array{model: ?string, fallbacks: list<string>}> $own
     *
     * @return list<string>
     */
    private static function retiredRoleFaults(string $purposes, array $roles, array $models, \DateTimeImmutable $today, array $own = []): array
    {
        $faults = [];
        $chains = [];

        foreach ($purposes::cases() as $case) {
            $key = null === self::ownModel($own, $case) ? 'du préréglage « '.$case->role()->value.' »' : 'de l\'usage « '.$case->value.' »';
            $chains[$key] = self::chainOf($case, $roles, $own);

            foreach (self::stageChainsOf($case, $roles, $own) as $stage => $chain) {
                $chains[\sprintf('de l\'étage « %s » de l\'usage « %s »', $stage, $case->value)] = $chain;
            }
        }

        foreach ($chains as $who => $chain) {
            if ([] === $chain) {
                continue;
            }

            $live = array_filter($chain, static function (string $name) use ($models, $today): bool {
                $retires = self::retirement($models[$name] ?? []);

                return null === $retires || $today < $retires;
            });

            if ([] === $live) {
                $faults[] = \sprintf('Tous les modèles %s sont retirés par leur fournisseur : en nommer un qui sert encore.', $who);
            }
        }

        return $faults;
    }
}
