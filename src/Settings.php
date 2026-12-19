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
     * @param array<string, mixed>                      $document    le document d'où ils sont tirés, normalisé
     * @param array<string, non-empty-list<ModelRoute>> $routes      par valeur de rôle : le modèle du rôle, puis ses replis dans l'ordre
     * @param array<string, Money>                      $perPurpose  par valeur d'usage
     * @param array<string, DataZone>                   $zones       par valeur d'usage, quand elle n'est pas celle par défaut
     * @param array<string, non-empty-list<ModelRoute>> $ownRoutes   par valeur d'usage, quand il a son propre modèle
     * @param array<string, Thinking>                   $ownThinking par valeur d'usage, quand il garde les modèles de son rôle avec sa propre réflexion
     * @param array<string, int>                        $ownRounds   par valeur d'usage, quand il a ses propres allers-retours
     * @param array<string, Money>                      $ownAnswers  par valeur d'usage, quand il a son propre plafond par réponse
     * @param array<string, FeatureMode>                $features    par valeur de fonction, quand elle n'est pas toujours activée
     * @param array<string, true>                       $offTools    par nom d'outil, ceux que l'admin a coupés
     * @param array<string, Pace>                       $paces       par clé, dans l'ordre déclaré : la première est celle d'un fil neuf
     * @param array<string, Role>                       $quick       par valeur d'usage, le rôle de son passage rapide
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
         *     models: array<string, array{model?: ?string, platform: string, family: string, region: ?string, retires?: ?string, voice?: ?string, prices: list<array{since: string, currency: string, input: float, cache_read: float, cache_write: float, output: float, thinking: ?float, search?: float}>}>,
         *     zones?: array{default: string, purposes: array<string, string>},
         *     rounds?: int,
         *     ceilings: array{daily: ?float, answer?: ?float, purposes: array<string, float>, person_hourly?: ?int, mcp_per_minute?: ?int},
         *     purposes?: array<string, array{model: ?string, fallbacks: list<non-empty-string>, thinking: ?string, rounds: ?int, answer: ?float, quick?: ?string}>,
         *     features?: array<string, string>,
         *     tools?: array<string, string>,
         *     paces?: array<string, array{label: string, role: string, quick?: ?string}>,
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

        $ownRoutes = [];
        $ownThinking = [];
        $ownRounds = [];
        $ownAnswers = [];
        $quick = [];

        foreach ($document['purposes'] ?? [] as $purpose => $own) {
            if (null !== $role = Role::tryFrom((string) ($own['quick'] ?? ''))) {
                $quick[$purpose] = $role;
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
        );
    }

    /**
     * @param array<string, array{label: string, role: string, quick?: ?string}> $paces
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
                $kept[$key] = new Pace($key, $pace['label'], $role, Role::tryFrom((string) ($pace['quick'] ?? '')));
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
     * Le modèle qui sert cet usage, avant tout repli : le sien, ou celui de son rôle.
     */
    public function routeFor(Purpose $purpose): ?ModelRoute
    {
        return $this->chainOf($purpose)[0] ?? null;
    }

    /**
     * Les modèles qu'un appel de cet usage peut essayer ce jour-là, dans l'ordre : le sien ou celui
     * de son rôle, puis ses replis, sans ceux que le fournisseur a retirés ni ceux qui sortent de
     * la zone de l'usage. Une allure déclarée prend le modèle de son rôle à la place ; une allure
     * inconnue est sans effet. Pour le passage rapide, ce sont les modèles de son rôle. Un modèle
     * nommé, pour le banc d'essai, est seul essayé, sans repli, et dans la zone de l'usage.
     *
     * @return list<ModelRoute>
     */
    public function routesFor(Purpose $purpose, \DateTimeImmutable $day, ?string $pace = null, bool $quick = false, ?string $model = null): array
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

        return array_values(array_filter(
            null === $role ? $this->chainOf($purpose) : $this->routes[$role->value] ?? [],
            static fn (ModelRoute $route): bool => !$route->isRetiredAt($day) && $zone->allows($route->region),
        ));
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

        $chain = $this->routes[$purpose->role()->value] ?? [];
        $thinking = $this->ownThinking[$value] ?? null;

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
     * Les noms des modèles que les rôles et les usages nomment, replis compris, chacun une fois.
     *
     * @return list<string>
     */
    public function usedModels(): array
    {
        $names = [];

        foreach ([...array_values($this->routes), ...array_values($this->ownRoutes)] as $chain) {
            foreach ($chain as $route) {
                $names[$route->name] = true;
            }
        }

        return array_keys($names);
    }

    /**
     * Le réglage de cette fonction pour toute l'application.
     */
    public function featureMode(Feature $feature): FeatureMode
    {
        return $this->features[$feature->value] ?? FeatureMode::On;
    }

    /**
     * Si l'admin laisse cette action à l'assistant.
     */
    public function toolOn(string $name): bool
    {
        return !isset($this->offTools[$name]);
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
