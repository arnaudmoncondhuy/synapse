<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Les réglages de l'IA d'une application : quel modèle tient chaque rôle, ce que coûte chaque
 * modèle, les plafonds, et le taux qui ramène les monnaies à celle des plafonds.
 *
 * Ils se lisent dans un document, celui qu'enregistre chaque version : rien n'est réglé ailleurs.
 */
final readonly class Settings
{
    /**
     * Les allers-retours d'outils d'une réponse, quand une version enregistrée avant que le
     * réglage existe ne le dit pas.
     */
    public const int DEFAULT_ROUNDS = 10;

    /**
     * @param array<string, mixed>                                     $document      le document d'où ils sont tirés, normalisé
     * @param array<string, non-empty-list<ModelRoute>>                $routes        par valeur de rôle : le modèle du rôle, puis ses replis dans l'ordre
     * @param array<string, Money>                                     $perPurpose    par valeur d'usage
     * @param array<string, DataZone>                                  $zones         par valeur d'usage, quand elle n'est pas celle par défaut
     * @param array<string, non-empty-list<ModelRoute>>                $ownRoutes     par valeur d'usage, quand il a son propre modèle
     * @param array<string, Thinking>                                  $ownThinking   par valeur d'usage, quand il garde les modèles de son rôle avec sa propre réflexion
     * @param array<string, int>                                       $ownRounds     par valeur d'usage, quand il a ses propres allers-retours
     * @param array<string, Money>                                     $ownAnswers    par valeur d'usage, quand il a son propre plafond par réponse
     * @param array<string, FeatureMode>                               $features      par valeur d'option, quand elle n'est pas toujours activée
     * @param array<string, true>                                      $offTools      par nom d'outil, ceux que l'admin a coupés
     * @param array<string, Pace>                                      $paces         par clé, dans l'ordre déclaré : la première est celle d'un fil neuf
     * @param array<string, Role>                                      $quick         par valeur d'usage, le rôle de son passage rapide
     * @param array<string, array<string, non-empty-list<ModelRoute>>> $stageRoutes   par valeur d'usage puis par étage, quand l'étage a son propre modèle
     * @param array<string, array<string, Role>>                       $stageRoles    par valeur d'usage puis par étage, quand les réglages changent son niveau
     * @param array<string, string>                                    $ownPresets    par valeur d'usage, le préréglage de l'application qui le sert
     * @param array<string, array<string, string>>                     $stagePresets  par valeur d'usage puis par étage, le préréglage de l'application qui le sert
     * @param array<string, string>                                    $presets       par nom, le nom lisible de chaque préréglage de l'application
     * @param array<string, array<string, Thinking>>                   $stageThinking par valeur d'usage puis par étage, quand les réglages changent sa réflexion
     * @param array<string, true>                                      $quickTools    par valeur d'usage, ceux dont le passage rapide peut se servir des outils
     */
    private function __construct(
        public array $document,
        public Exchange $exchange,
        private array $routes,
        public ?Money $daily,
        private array $perPurpose,
        public ?Money $answer,
        public int $rounds,
        public DataZone $zone,
        private array $zones,
        private array $ownRoutes = [],
        private array $ownThinking = [],
        private array $ownRounds = [],
        private array $ownAnswers = [],
        private array $features = [],
        private array $paces = [],
        private array $quick = [],
        private array $offTools = [],
        private array $stageRoutes = [],
        private array $stageRoles = [],
        private array $stageThinking = [],
        private array $ownPresets = [],
        private array $stagePresets = [],
        private array $presets = [],
        private array $quickTools = [],
    ) {
    }

    /**
     * @param array<string, mixed> $document un document déjà validé, sous sa forme normalisée
     */
    public static function fromDocument(array $document): self
    {
        /** @var array{
         *     currency: string,
         *     exchange_rates: array<string, float>,
         *     roles: array<string, array{model: non-empty-string, fallbacks?: list<non-empty-string>, thinking: ?string}>,
         *     presets?: array<string, array{label: string, model: non-empty-string, fallbacks?: list<non-empty-string>, thinking: ?string}>,
         *     models: array<string, array{model?: ?string, platform: string, family: string, region: ?string, retires?: ?string, voice?: ?string, prices: list<array{since: string, currency: string, input: float, cache_read: float, cache_write: float, output: float, thinking: ?float, search?: float}>}>,
         *     zones?: array{default: string, purposes: array<string, string>},
         *     rounds?: int,
         *     ceilings: array{daily: ?float, answer?: ?float, purposes: array<string, float>, person_hourly?: ?int, mcp_per_minute?: ?int, reserve?: array{amount: float, purposes: list<string>, stages: array<string, list<string>>}, accounts?: array{daily?: float, monthly?: float, purposes: array<string, float>}, urgent?: float, gestures?: array<string, array{max: int, hours: ?int}>},
         *     purposes?: array<string, array{preset?: ?string, model: ?string, fallbacks: list<non-empty-string>, thinking: ?string, rounds: ?int, answer: ?float, quick?: ?string, quick_tools?: bool, quota_retry?: array{times: int, seconds: float, longest: ?float}, stages?: array<string, array{role: ?string, preset?: ?string, model: ?string, fallbacks: list<non-empty-string>, thinking: ?string}>}>,
         *     features?: array<string, string>,
         *     tools?: array<string, string>,
         *     paces?: array<string, array{label: string, role: string, quick?: ?string, quick_tools?: bool}>,
         * } $document
         */
        $reference = Currency::from($document['currency']);
        $routes = [];

        foreach ($document['roles'] as $role => $settings) {
            $thinking = null === $settings['thinking'] ? null : Thinking::from($settings['thinking']);
            $routes[$role] = array_map(
                static fn (string $name): ModelRoute => self::routeOf($name, $document['models'][$name], $thinking),
                [$settings['model'], ...$settings['fallbacks'] ?? []],
            );
        }

        $presets = [];

        foreach ($document['presets'] ?? [] as $name => $preset) {
            if (isset($routes[$name]) || null !== Role::tryFrom((string) $name)) {
                continue;
            }

            $thinking = null === $preset['thinking'] ? null : Thinking::from($preset['thinking']);
            $routes[$name] = array_map(
                static fn (string $model): ModelRoute => self::routeOf($model, $document['models'][$model], $thinking),
                [$preset['model'], ...$preset['fallbacks'] ?? []],
            );
            $presets[(string) $name] = $preset['label'];
        }

        $ownPresets = [];
        $stagePresets = [];
        $ownRoutes = [];
        $ownThinking = [];
        $ownRounds = [];
        $ownAnswers = [];
        $quick = [];
        $quickTools = [];
        $stageRoutes = [];
        $stageRoles = [];
        $stageThinking = [];

        foreach ($document['purposes'] ?? [] as $purpose => $own) {
            foreach ($own['stages'] ?? [] as $stage => $at) {
                if (null !== $at['model'] && '' !== $at['model']) {
                    $stageRoutes[$purpose][$stage] = array_map(
                        static fn (string $name): ModelRoute => self::routeOf($name, $document['models'][$name], null),
                        [$at['model'], ...$at['fallbacks']],
                    );
                }

                if (\is_string($at['preset'] ?? null) && isset($presets[$at['preset']])) {
                    $stagePresets[$purpose][$stage] = $at['preset'];
                }

                if (null !== $role = Role::tryFrom((string) $at['role'])) {
                    $stageRoles[$purpose][$stage] = $role;
                }

                if (null !== $at['thinking']) {
                    $stageThinking[$purpose][$stage] = Thinking::from($at['thinking']);
                }
            }

            if (\is_string($own['preset'] ?? null) && isset($presets[$own['preset']])) {
                $ownPresets[$purpose] = $own['preset'];
            }

            if (null !== $role = Role::tryFrom((string) ($own['quick'] ?? ''))) {
                $quick[$purpose] = $role;
            }

            if (true === ($own['quick_tools'] ?? false)) {
                $quickTools[$purpose] = true;
            }

            $thinking = null === $own['thinking'] ? null : Thinking::from($own['thinking']);

            if (null !== $own['model'] && '' !== $own['model']) {
                $ownRoutes[$purpose] = array_map(
                    static fn (string $name): ModelRoute => self::routeOf($name, $document['models'][$name], $thinking),
                    [$own['model'], ...$own['fallbacks']],
                );
            } elseif (null !== $thinking) {
                $ownThinking[$purpose] = $thinking;
            }

            if (null !== $own['rounds']) {
                $ownRounds[$purpose] = $own['rounds'];
            }

            if (null !== $own['answer']) {
                $ownAnswers[$purpose] = Money::of($own['answer'], $reference);
            }
        }

        return new self(
            $document,
            new Exchange($reference, $document['exchange_rates']),
            $routes,
            null === $document['ceilings']['daily'] ? null : Money::of($document['ceilings']['daily'], $reference),
            array_map(static fn (float $amount): Money => Money::of($amount, $reference), $document['ceilings']['purposes']),
            null === ($document['ceilings']['answer'] ?? null) ? null : Money::of($document['ceilings']['answer'], $reference),
            $document['rounds'] ?? self::DEFAULT_ROUNDS,
            DataZone::from($document['zones']['default'] ?? DataZone::Europe->value),
            array_map(static fn (string $zone): DataZone => DataZone::from($zone), $document['zones']['purposes'] ?? []),
            $ownRoutes,
            $ownThinking,
            $ownRounds,
            $ownAnswers,
            array_filter(
                array_map(static fn (string $mode): FeatureMode => FeatureMode::from($mode), $document['features'] ?? []),
                static fn (FeatureMode $mode): bool => FeatureMode::On !== $mode,
            ),
            self::pacesOf($document['paces'] ?? []),
            $quick,
            array_fill_keys(array_keys(array_filter($document['tools'] ?? [], static fn (string $mode): bool => FeatureMode::Off->value === $mode)), true),
            $stageRoutes,
            $stageRoles,
            $stageThinking,
            $ownPresets,
            $stagePresets,
            $presets,
            $quickTools,
        );
    }

    /**
     * @param array<string, array{label: string, role: string, quick?: ?string, quick_tools?: bool}> $paces
     *
     * @return array<string, Pace>
     */
    private static function pacesOf(array $paces): array
    {
        $kept = [];

        foreach ($paces as $key => $pace) {
            $key = (string) $key;
            $role = Role::tryFrom($pace['role']);

            if ('' !== $key && '' !== $pace['label'] && null !== $role) {
                $kept[$key] = new Pace($key, $pace['label'], $role, Role::tryFrom((string) ($pace['quick'] ?? '')), true === ($pace['quick_tools'] ?? false));
            }
        }

        return $kept;
    }

    /**
     * @param non-empty-string                                                                                                                                                                                                                                                          $name
     * @param array{model?: ?string, platform: string, family: string, region: ?string, retires?: ?string, voice?: ?string, prices: list<array{since: string, currency: string, input: float, cache_read: float, cache_write: float, output: float, thinking: ?float, search?: float}>} $model
     */
    private static function routeOf(string $name, array $model, ?Thinking $thinking): ModelRoute
    {
        $retires = $model['retires'] ?? null;

        return new ModelRoute(
            '' === ($model['model'] ?? '') ? $name : (string) $model['model'],
            $model['platform'],
            Family::from($model['family']),
            $model['region'],
            new Tariff(array_map(static fn (array $price): Price => new Price(
                new \DateTimeImmutable($price['since']),
                Currency::from($price['currency']),
                $price['input'],
                $price['cache_read'],
                $price['cache_write'],
                $price['output'],
                $price['thinking'],
                $price['search'] ?? 0.0,
            ), $model['prices'])),
            $thinking,
            $name,
            null === $retires ? null : new \DateTimeImmutable($retires),
            '' === ($model['voice'] ?? '') ? null : (string) $model['voice'],
        );
    }

    /**
     * Le modèle qui tient le rôle, avant tout repli.
     */
    public function route(Role $role): ?ModelRoute
    {
        return $this->routes[$role->value][0] ?? null;
    }

    /**
     * Le modèle qui sert cet usage, avant tout repli : le sien, ou celui de son rôle. Pour un étage,
     * celui de l'étage ({@see self::routesFor()}).
     *
     * @throws \InvalidArgumentException quand l'usage ne déclare pas cet étage
     */
    public function routeFor(Purpose $purpose, ?string $stage = null): ?ModelRoute
    {
        return (null === $stage ? $this->chainOf($purpose) : $this->stageChain($purpose, $stage, null))[0] ?? null;
    }

    /**
     * L'ancien nom de {@see startingPresetOf()}.
     *
     * @deprecated depuis 0.12 : {@see startingPresetOf()}
     */
    public function levelOf(Purpose $purpose, ?string $stage = null): ?Role
    {
        return $this->startingPresetOf($purpose, $stage);
    }

    /**
     * Le préréglage de départ dont les modèles servent cet usage, ou cet étage ; nul quand les
     * réglages lui nomment son propre modèle, ou qu'un préréglage de l'application le sert
     * ({@see presetOf()}). Un étage sans préréglage prend celui de l'usage.
     *
     * @throws \InvalidArgumentException quand l'usage ne déclare pas cet étage
     */
    public function startingPresetOf(Purpose $purpose, ?string $stage = null): ?Role
    {
        $value = (string) $purpose->value;

        if (null !== $stage) {
            $declared = Stage::named($purpose, $stage);

            if (isset($this->stageRoutes[$value][$stage]) || isset($this->stagePresets[$value][$stage])) {
                return null;
            }

            $role = $this->stageRoles[$value][$stage] ?? (null === $this->codePreset($declared) ? $declared->role : null);

            if (null !== $role) {
                return $role;
            }

            if (null !== $this->codePreset($declared)) {
                return null;
            }
        }

        return isset($this->ownRoutes[$value]) || null !== $this->presetOf($purpose) ? null : $purpose->role();
    }

    /**
     * Le préréglage de l'application qui sert cet usage, ou cet étage : celui que les réglages
     * nomment, sinon celui que le code déclare ({@see PresetPurpose}) quand les réglages le
     * déclarent ; nul sinon.
     */
    public function presetOf(Purpose $purpose, ?string $stage = null): ?string
    {
        $value = (string) $purpose->value;

        if (null !== $stage) {
            Stage::named($purpose, $stage);

            if (isset($this->stageRoutes[$value][$stage])) {
                return null;
            }

            if (isset($this->stagePresets[$value][$stage])) {
                return $this->stagePresets[$value][$stage];
            }

            if (isset($this->stageRoles[$value][$stage])) {
                return null;
            }

            $declared = Stage::named($purpose, $stage);

            if (null !== $this->codePreset($declared)) {
                return $this->codePreset($declared);
            }

            if (null !== $declared->role) {
                return null;
            }
        }

        if (isset($this->ownRoutes[$value])) {
            return null;
        }

        $preset = $this->ownPresets[$value] ?? ($purpose instanceof PresetPurpose ? $purpose->preset() : null);

        return null !== $preset && isset($this->presets[$preset]) ? $preset : null;
    }

    /**
     * Le préréglage que le code donne à cet étage, quand les réglages le déclarent.
     */
    private function codePreset(Stage $stage): ?string
    {
        return null !== $stage->preset && isset($this->presets[$stage->preset]) ? $stage->preset : null;
    }

    /**
     * Les préréglages que l'application ajoute, par nom, avec leur nom lisible.
     *
     * @return array<string, string>
     */
    public function presets(): array
    {
        return $this->presets;
    }

    /**
     * Les modèles qu'un appel de cet usage peut essayer ce jour-là, dans l'ordre : le sien ou celui
     * de son rôle, puis ses replis, sans ceux que le fournisseur a retirés ni ceux qui sortent de
     * la zone de l'usage. Une allure déclarée prend le modèle de son rôle à la place ; une allure
     * inconnue est sans effet. Pour le passage rapide, ce sont les modèles de son rôle. Un modèle
     * nommé, pour le banc d'essai, est seul essayé, sans repli, et dans la zone de l'usage.
     *
     * Pour un étage, ce sont les modèles que les réglages lui nomment, sinon ceux de son niveau
     * (celui des réglages, sinon celui qu'il déclare), sinon ceux de l'usage, allure comprise ; avec
     * la réflexion des réglages de l'étage, sinon celle qu'il déclare, sinon celle de ces modèles.
     *
     * @return list<ModelRoute>
     *
     * @throws \InvalidArgumentException quand l'usage ne déclare pas cet étage
     */
    public function routesFor(Purpose $purpose, \DateTimeImmutable $day, ?string $pace = null, bool $quick = false, ?string $model = null, ?string $stage = null): array
    {
        $zone = $this->zoneFor($purpose);

        if (null !== $model) {
            $route = $this->model($model);

            return null === $route || $route->isRetiredAt($day) || !$zone->allows($route->region) ? [] : [$route];
        }

        $chosen = null === $pace ? null : $this->pace($pace);
        $role = $quick ? $this->quickFor($purpose, $pace) : $chosen?->role;

        if ($quick && null === $role) {
            return [];
        }

        if (null !== $stage && !$quick) {
            $chain = $this->stageChain($purpose, $stage, $chosen);
        } else {
            $chain = null === $role ? $this->chainOf($purpose) : $this->routes[$role->value] ?? [];
        }

        return array_values(array_filter(
            $chain,
            static fn (ModelRoute $route): bool => !$route->isRetiredAt($day) && $zone->allows($route->region),
        ));
    }

    /**
     * Combien de recherches sur internet une réponse de cet usage fait au plus ; nul : à l'idée du
     * fournisseur.
     */
    public function searchesFor(Purpose $purpose): ?int
    {
        $own = $this->document['purposes'][(string) $purpose->value] ?? null;

        return \is_array($own) && \is_int($own['searches'] ?? null) ? $own['searches'] : null;
    }

    /**
     * Comment cet usage redemande le même modèle quand le quota de son fournisseur est atteint ;
     * nul : il ne le redemande pas.
     */
    public function quotaRetryFor(Purpose $purpose): ?QuotaRetry
    {
        $own = $this->document['purposes'][(string) $purpose->value]['quota_retry'] ?? null;

        if (!\is_array($own) || !\is_int($own['times'] ?? null)) {
            return null;
        }

        return new QuotaRetry($own['times'], (float) ($own['seconds'] ?? QuotaRetry::FIRST_PAUSE), isset($own['longest']) ? (float) $own['longest'] : null);
    }

    /**
     * @return list<string> les usages, par leur valeur, qui redemandent le même modèle quand le quota est atteint
     */
    public function purposesRetryingQuota(): array
    {
        $purposes = \is_array($this->document['purposes'] ?? null) ? $this->document['purposes'] : [];

        return array_map(strval(...), array_keys(array_filter($purposes, static fn (mixed $own): bool => \is_array($own) && isset($own['quota_retry']))));
    }

    /**
     * Combien d'allers-retours d'outils une réponse de cet usage peut faire.
     */
    public function roundsFor(Purpose $purpose): int
    {
        return $this->ownRounds[(string) $purpose->value] ?? $this->rounds;
    }

    /**
     * Ce qu'une réponse de cet usage peut dépenser, tous ses appels ensemble.
     */
    public function answerCeilingFor(Purpose $purpose): ?Money
    {
        return $this->ownAnswers[(string) $purpose->value] ?? $this->answer;
    }

    /**
     * @return list<ModelRoute>
     */
    private function chainOf(Purpose $purpose): array
    {
        $value = (string) $purpose->value;

        if (isset($this->ownRoutes[$value])) {
            return $this->ownRoutes[$value];
        }

        $preset = $this->presetOf($purpose);
        $chain = $this->routes[$preset ?? $purpose->role()->value] ?? [];
        $thinking = $this->ownThinking[$value] ?? null;

        return null === $thinking ? $chain : array_map(static fn (ModelRoute $route): ModelRoute => $route->thinking($thinking), $chain);
    }

    /**
     * @return list<ModelRoute>
     */
    private function stageChain(Purpose $purpose, string $stage, ?Pace $pace): array
    {
        $declared = Stage::named($purpose, $stage);
        $value = (string) $purpose->value;
        $thinking = $this->stageThinking[$value][$stage] ?? $declared->thinking;
        $set = $this->stageRoles[$value][$stage] ?? null;
        $code = null === $set ? $this->codePreset($declared) : null;
        $role = $set ?? $declared->role;

        $chain = match (true) {
            isset($this->stageRoutes[$value][$stage]) => $this->stageRoutes[$value][$stage],
            isset($this->stagePresets[$value][$stage]) => $this->routes[$this->stagePresets[$value][$stage]] ?? [],
            null !== $code => $this->routes[$code] ?? [],
            null !== $role => $this->routes[$role->value] ?? [],
            null !== $pace => $this->routes[$pace->role->value] ?? [],
            default => $this->chainOf($purpose),
        };

        return null === $thinking ? $chain : array_map(static fn (ModelRoute $route): ModelRoute => $route->thinking($thinking), $chain);
    }

    /**
     * Le modèle déclaré sous ce nom, hors de tout rôle.
     */
    public function model(string $name): ?ModelRoute
    {
        /** @var array<string, array{model?: ?string, platform: string, family: string, region: ?string, retires?: ?string, voice?: ?string, prices: list<array{since: string, currency: string, input: float, cache_read: float, cache_write: float, output: float, thinking: ?float, search?: float}>}> $models */
        $models = $this->document['models'];

        return isset($models[$name]) && '' !== $name ? self::routeOf($name, $models[$name], null) : null;
    }

    /**
     * Les noms des modèles que les rôles, les usages et leurs étages nomment, replis compris, chacun une fois.
     *
     * @return list<string>
     */
    public function usedModels(): array
    {
        $names = [];

        foreach ([...array_values($this->routes), ...array_values($this->ownRoutes), ...array_merge([], ...array_values(array_map(array_values(...), $this->stageRoutes)))] as $chain) {
            foreach ($chain as $route) {
                $names[$route->name] = true;
            }
        }

        return array_keys($names);
    }

    /**
     * Le réglage de cette option pour toute l'application.
     */
    public function featureMode(Feature $feature): FeatureMode
    {
        return $this->features[$feature->value] ?? FeatureMode::On;
    }

    /**
     * Si l'admin laisse cet outil à l'assistant.
     */
    public function toolOn(string $name): bool
    {
        return !isset($this->offTools[$name]);
    }

    /**
     * Si les réglages laissent cette protection active, par son nom.
     */
    public function protectionOn(string $name): bool
    {
        return FeatureMode::Off->value !== ($this->document['protections'][$name] ?? null);
    }

    public function zoneFor(Purpose $purpose): DataZone
    {
        return $this->zones[(string) $purpose->value] ?? $this->zone;
    }

    public function ceilingFor(Purpose $purpose): ?Money
    {
        return $this->perPurpose[(string) $purpose->value] ?? null;
    }

    /**
     * Les allures que la personne peut choisir, dans l'ordre déclaré.
     *
     * @return list<Pace>
     */
    public function paces(): array
    {
        return array_values($this->paces);
    }

    public function pace(string $key): ?Pace
    {
        return $this->paces[$key] ?? null;
    }

    /**
     * Le rôle du passage rapide d'une réponse : celui de l'allure du fil quand elle en a une, sinon
     * celui de l'usage ; nul quand la réponse n'en a pas.
     */
    public function quickFor(Purpose $purpose, ?string $pace = null): ?Role
    {
        $chosen = null === $pace ? null : $this->pace($pace);

        return null === $chosen ? $this->quick[(string) $purpose->value] ?? null : $chosen->quick;
    }

    /**
     * Si le passage rapide d'une réponse peut se servir des outils : d'après l'allure du fil quand
     * elle en a une, sinon d'après l'usage.
     */
    public function quickToolsFor(Purpose $purpose, ?string $pace = null): bool
    {
        $chosen = null === $pace ? null : $this->pace($pace);

        return null === $chosen ? isset($this->quickTools[(string) $purpose->value]) : $chosen->quickTools;
    }

    /**
     * Après combien d'échecs de suite un modèle est mis de côté.
     */
    public function setAsideAfter(): int
    {
        $after = $this->document['set_aside']['after'] ?? null;

        return \is_int($after) && $after > 0 ? $after : 3;
    }

    /**
     * La durée de la pause d'un modèle qui en est à tant d'échecs de suite, ou nulle quand il n'en
     * est pas encore à être mis de côté : la première pause, puis la suivante à chaque nouvel échec,
     * la dernière valant pour toutes les suivantes.
     */
    public function setAsideFor(int $failures): ?\DateInterval
    {
        $after = $this->setAsideAfter();

        if ($failures < $after) {
            return null;
        }

        $minutes = $this->document['set_aside']['minutes'] ?? null;
        $minutes = \is_array($minutes) && [] !== $minutes ? array_values(array_filter($minutes, \is_int(...))) : [5, 15, 60, 240];
        $chosen = $minutes[min($failures - $after, \count($minutes) - 1)] ?? 5;

        return new \DateInterval('PT'.max(1, $chosen).'M');
    }

    /**
     * La part du plafond du jour gardée pour certains usages ou étages, ou nulle sans réserve ou
     * sans plafond du jour.
     */
    public function reserve(): ?Money
    {
        $amount = $this->document['ceilings']['reserve']['amount'] ?? null;

        return null === $this->daily || !\is_float($amount) && !\is_int($amount) ? null : Money::of((float) $amount, $this->exchange->reference);
    }

    /**
     * Si cet usage, ou cet étage de l'usage, a droit à la réserve du plafond du jour.
     */
    public function mayUseReserve(Purpose $purpose, ?string $stage = null): bool
    {
        $reserve = $this->document['ceilings']['reserve'] ?? null;

        if (!\is_array($reserve)) {
            return false;
        }

        $value = (string) $purpose->value;
        $purposes = \is_array($reserve['purposes'] ?? null) ? $reserve['purposes'] : [];
        $stages = \is_array($reserve['stages'][$value] ?? null) ? $reserve['stages'][$value] : [];

        return \in_array($value, $purposes, true) || (null !== $stage && \in_array($stage, $stages, true));
    }

    /**
     * Ce qu'une seule personne dépense au plus par jour, tous usages ensemble, ou nul sans plafond.
     */
    public function accountDaily(): ?Money
    {
        $amount = $this->document['ceilings']['accounts']['daily'] ?? null;

        return \is_float($amount) || \is_int($amount) ? Money::of((float) $amount, $this->exchange->reference) : null;
    }

    /**
     * Ce qu'une seule personne dépense au plus par mois, tous usages ensemble, ou nul sans plafond.
     */
    public function accountMonthly(): ?Money
    {
        $amount = $this->document['ceilings']['accounts']['monthly'] ?? null;

        return \is_float($amount) || \is_int($amount) ? Money::of((float) $amount, $this->exchange->reference) : null;
    }

    /**
     * Ce qu'une seule personne dépense au plus par jour pour cet usage, ou nul sans plafond.
     */
    public function accountCeilingFor(Purpose $purpose): ?Money
    {
        $amount = $this->document['ceilings']['accounts']['purposes'][(string) $purpose->value] ?? null;

        return \is_float($amount) || \is_int($amount) ? Money::of((float) $amount, $this->exchange->reference) : null;
    }

    /**
     * Le montant écrit sous « urgent » dans les plafonds, ou nul. Aucun réveil ne le lit.
     */
    public function urgentReserve(): ?Money
    {
        $amount = $this->document['ceilings']['urgent'] ?? null;

        return \is_float($amount) || \is_int($amount) ? Money::of((float) $amount, $this->exchange->reference) : null;
    }

    /**
     * Combien de fois chaque geste borné se fait au plus, par son nom, et sur combien d'heures
     * glissantes (nul : sur le jour).
     *
     * @return array<string, array{max: int, hours: ?int}>
     */
    public function gestureLimits(): array
    {
        $limits = [];

        foreach (\is_array($this->document['ceilings']['gestures'] ?? null) ? $this->document['ceilings']['gestures'] : [] as $name => $limit) {
            if (\is_array($limit) && \is_int($limit['max'] ?? null)) {
                $limits[(string) $name] = ['max' => $limit['max'], 'hours' => \is_int($limit['hours'] ?? null) ? $limit['hours'] : null];
            }
        }

        return $limits;
    }

    /**
     * Le plus d'appels au modèle qu'une personne fait en une heure, ou nul sans limite.
     */
    public function personHourlyCalls(): ?int
    {
        $limit = $this->document['ceilings']['person_hourly'] ?? null;

        return \is_int($limit) ? $limit : null;
    }

    /**
     * Le plus d'appels d'outils qu'un agent MCP fait en une minute au nom d'une personne, ou nul sans limite.
     */
    public function mcpCallsPerMinute(): ?int
    {
        $limit = $this->document['ceilings']['mcp_per_minute'] ?? null;

        return \is_int($limit) ? $limit : null;
    }
}
