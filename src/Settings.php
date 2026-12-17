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
     * @param array<string, mixed>      $document   le document d'où ils sont tirés, normalisé
     * @param array<string, ModelRoute> $routes     par valeur de rôle
     * @param array<string, Money>      $perPurpose par valeur d'usage
     */
    private function __construct(
        public array $document,
        public Exchange $exchange,
        private array $routes,
        public ?Money $daily,
        private array $perPurpose,
        public ?Money $answer,
        public int $rounds,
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
         *     roles: array<string, array{model: non-empty-string, thinking: ?string}>,
         *     models: array<string, array{platform: string, family: string, region: ?string, prices: list<array{since: string, currency: string, input: float, cache_read: float, cache_write: float, output: float, thinking: ?float, search?: float}>}>,
         *     rounds?: int,
         *     ceilings: array{daily: ?float, answer?: ?float, purposes: array<string, float>},
         * } $document
         */
        $reference = Currency::from($document['currency']);
        $routes = [];

        foreach ($document['roles'] as $role => $settings) {
            $model = $document['models'][$settings['model']];
            $routes[$role] = new ModelRoute(
                $settings['model'],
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
                null === $settings['thinking'] ? null : Thinking::from($settings['thinking']),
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
        );
    }

    public function route(Role $role): ?ModelRoute
    {
        return $this->routes[$role->value] ?? null;
    }

    public function ceilingFor(Purpose $purpose): ?Money
    {
        return $this->perPurpose[(string) $purpose->value] ?? null;
    }
}
