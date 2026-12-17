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
     * @param array<string, mixed>                      $document   le document d'où ils sont tirés, normalisé
     * @param array<string, non-empty-list<ModelRoute>> $routes     par valeur de rôle : le modèle du rôle, puis ses replis dans l'ordre
     * @param array<string, Money>                      $perPurpose par valeur d'usage
     * @param array<string, DataZone>                   $zones      par valeur d'usage, quand elle n'est pas celle par défaut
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
         *     models: array<string, array{model?: ?string, platform: string, family: string, region: ?string, retires?: ?string, prices: list<array{since: string, currency: string, input: float, cache_read: float, cache_write: float, output: float, thinking: ?float, search?: float}>}>,
         *     zones?: array{default: string, purposes: array<string, string>},
         *     rounds?: int,
         *     ceilings: array{daily: ?float, answer?: ?float, purposes: array<string, float>},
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
        );
    }

    /**
     * @param non-empty-string                                                                                                                                                                                                                                         $name
     * @param array{model?: ?string, platform: string, family: string, region: ?string, retires?: ?string, prices: list<array{since: string, currency: string, input: float, cache_read: float, cache_write: float, output: float, thinking: ?float, search?: float}>} $model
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
     * Les modèles qu'un appel de cet usage peut essayer ce jour-là, dans l'ordre : celui du rôle
     * puis ses replis, sans ceux que le fournisseur a retirés ni ceux qui sortent de la zone de
     * l'usage.
     *
     * @return list<ModelRoute>
     */
    public function routesFor(Purpose $purpose, \DateTimeImmutable $day): array
    {
        $zone = $this->zoneFor($purpose);

        return array_values(array_filter(
            $this->routes[$purpose->role()->value] ?? [],
            static fn (ModelRoute $route): bool => !$route->isRetiredAt($day) && $zone->allows($route->region),
        ));
    }

    /**
     * Le modèle déclaré sous ce nom, hors de tout rôle.
     */
    public function model(string $name): ?ModelRoute
    {
        /** @var array<string, array{model?: ?string, platform: string, family: string, region: ?string, retires?: ?string, prices: list<array{since: string, currency: string, input: float, cache_read: float, cache_write: float, output: float, thinking: ?float, search?: float}>}> $models */
        $models = $this->document['models'];

        return isset($models[$name]) && '' !== $name ? self::routeOf($name, $models[$name], null) : null;
    }

    /**
     * Les noms des modèles que les rôles nomment, replis compris, chacun une fois.
     *
     * @return list<string>
     */
    public function usedModels(): array
    {
        $names = [];

        foreach ($this->routes as $chain) {
            foreach ($chain as $route) {
                $names[$route->name] = true;
            }
        }

        return array_keys($names);
    }

    public function zoneFor(Purpose $purpose): DataZone
    {
        return $this->zones[(string) $purpose->value] ?? $this->zone;
    }

    public function ceilingFor(Purpose $purpose): ?Money
    {
        return $this->perPurpose[(string) $purpose->value] ?? null;
    }
}
