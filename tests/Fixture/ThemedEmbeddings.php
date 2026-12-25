<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Fixture;

use ArnaudMoncondhuy\Synapse\Bridge\Google\VertexPlatforms;
use ArnaudMoncondhuy\Synapse\Editing\SettingsSchema;
use ArnaudMoncondhuy\Synapse\Gateway\Ceilings;
use ArnaudMoncondhuy\Synapse\Gateway\Gateway;
use ArnaudMoncondhuy\Synapse\Memory\GatewayMemoryEmbeddings;
use ArnaudMoncondhuy\Synapse\Origins;
use ArnaudMoncondhuy\Synapse\SettingsVersion;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryCallLog;
use ArnaudMoncondhuy\Synapse\Testing\InMemorySettingsStore;
use Psr\Clock\ClockInterface;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;

/**
 * Une vraie porte vers Vertex AI dont seul le client HTTP est simulé, et qui rend des empreintes de
 * seize nombres : un par thème, allumé quand le texte en contient un mot. Deux textes du même
 * thème sont proches par le sens sans partager un seul mot.
 */
final class ThemedEmbeddings
{
    public const int DIMENSIONS = 16;

    /** @var list<list<string>> */
    private const array THEMES = [
        ['voiture', 'garage', 'pneu', 'vidange', 'auto'],
        ['four', 'recette', 'gâteau', 'cuisine', 'pâtisserie'],
        ['médecin', 'docteur', 'ordonnance', 'santé'],
        ['banque', 'virement', 'impôts', 'argent'],
    ];

    /** @var list<string> les textes partis chez le fournisseur */
    public array $sent = [];

    public bool $failing = false;

    /**
     * Les empreintes de la mémoire par cette porte, sous l'usage {@see EmbeddingPurpose::Memory}.
     *
     * @param array<string, float>                                          $purposes le plafond du jour de chaque usage
     * @param array{daily?: float, purposes?: array<string, float>}|array{} $accounts les plafonds du jour de chaque personne
     */
    public function embeddings(ClockInterface $clock, InMemoryCallLog $log = new InMemoryCallLog(), ?float $daily = null, array $purposes = [], array $accounts = [], float $share = GatewayMemoryEmbeddings::SEARCH_SHARE, ?Origins $origins = null): GatewayMemoryEmbeddings
    {
        $store = self::store($clock, $daily, $purposes, $accounts);

        return new GatewayMemoryEmbeddings($this->gatewayOn($store, $clock, $log, $origins), EmbeddingPurpose::Memory, self::DIMENSIONS, new Ceilings($log, $clock, $store), $share, $origins);
    }

    public function gateway(ClockInterface $clock, InMemoryCallLog $log = new InMemoryCallLog(), ?float $daily = null): Gateway
    {
        return $this->gatewayOn(self::store($clock, $daily), $clock, $log);
    }

    /**
     * @param array<string, float>                                          $purposes
     * @param array{daily?: float, purposes?: array<string, float>}|array{} $accounts
     */
    private static function store(ClockInterface $clock, ?float $daily, array $purposes = [], array $accounts = []): InMemorySettingsStore
    {
        $price = [['since' => '2026-01-01', 'currency' => 'USD', 'input' => 0.20, 'output' => 0.0]];
        $store = new InMemorySettingsStore();
        $store->add(new SettingsVersion('v1', $clock->now(), 'test', null, SettingsSchema::normalize([
            'currency' => 'USD',
            'zones' => ['default' => 'any'],
            'roles' => ['light' => ['model' => 'empreintes'], 'embedding' => ['model' => 'empreintes']],
            'models' => ['empreintes' => ['model' => 'gemini-embedding-2', 'platform' => 'vertex', 'family' => 'gemini', 'region' => 'global', 'prices' => $price]],
            'ceilings' => ['daily' => $daily, 'purposes' => $purposes, ...([] === $accounts ? [] : ['accounts' => $accounts])],
        ])));

        return $store;
    }

    private function gatewayOn(InMemorySettingsStore $store, ClockInterface $clock, InMemoryCallLog $log, ?Origins $origins = null): Gateway
    {
        $http = new MockHttpClient(function (string $method, string $url, array $options): JsonMockResponse {
            if ($this->failing) {
                return new JsonMockResponse(['error' => ['message' => 'En panne.']], ['http_code' => 503]);
            }

            $body = json_decode((string) ($options['body'] ?? '{}'), true);
            \assert(\is_array($body) && \is_array($body['requests'] ?? null));
            $embeddings = [];

            foreach ($body['requests'] as $request) {
                $text = (string) $request['content']['parts'][0]['text'];
                $this->sent[] = $text;
                $embeddings[] = ['values' => self::vector($text)];
            }

            return new JsonMockResponse(['embeddings' => $embeddings, 'usageMetadata' => ['promptTokenCount' => 1000]]);
        });

        return new Gateway($store, new ServiceLocator(['vertex' => static fn (): VertexPlatforms => new VertexPlatforms('projet-test', $http)]), new Ceilings($log, $clock), $log, $clock, new NullLogger(), origins: $origins);
    }

    /**
     * @return list<float>
     */
    public static function vector(string $text): array
    {
        $text = mb_strtolower($text);
        $vector = array_fill(0, self::DIMENSIONS, 0.0);
        $vector[self::DIMENSIONS - 1] = 0.05;

        foreach (self::THEMES as $index => $words) {
            foreach ($words as $word) {
                if (str_contains($text, $word)) {
                    $vector[$index] = 1.0;
                }
            }
        }

        return $vector;
    }
}
