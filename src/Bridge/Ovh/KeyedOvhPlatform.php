<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Ovh;

use ArnaudMoncondhuy\Synapse\Gateway\BatchesEmbeddings;
use ArnaudMoncondhuy\Synapse\Gateway\KeyedPlatform;
use ArnaudMoncondhuy\Synapse\Gateway\KeyReading;
use ArnaudMoncondhuy\Synapse\MissingProviderKey;
use ArnaudMoncondhuy\Synapse\ProviderKeys;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\ModelCatalog\ModelCatalogInterface;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Result\DeferredResult;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * OVH AI Endpoints ({@see OvhPlatform}) avec la clé que l'application donne à chaque appel : une clé
 * changée sert dès le suivant.
 */
final class KeyedOvhPlatform implements PlatformInterface, BatchesEmbeddings, KeyedPlatform
{
    private ?OvhPlatform $served = null;

    /** L'empreinte de la clé avec laquelle la plateforme est préparée. */
    private string $print = '';

    public function __construct(
        private readonly ProviderKeys $keys,
        private readonly string $name,
        private readonly HttpClientInterface $httpClient,
        private readonly ?EventDispatcherInterface $events = null,
    ) {
    }

    public function invoke(string|Model $model, array|string|object $input, array $options = []): DeferredResult
    {
        $key = $this->key();
        $print = hash('sha256', $key);

        if (null === $this->served || $print !== $this->print) {
            $this->served = new OvhPlatform($key, $this->httpClient, $this->events);
            $this->print = $print;
        }

        return $this->served->invoke($model, $input, $options);
    }

    public function getModelCatalog(): ModelCatalogInterface
    {
        return new OvhCatalog();
    }

    public function embeddingBatch(string $model): int
    {
        return OvhPlatform::BATCH;
    }

    public function checkKey(): void
    {
        $this->key();
    }

    /**
     * @return non-empty-string
     *
     * @throws MissingProviderKey
     */
    private function key(): string
    {
        $key = KeyReading::of($this->keys, $this->name);

        return 1 === preg_match('/^[\x21-\x7E]+$/D', $key) ? $key : throw MissingProviderKey::unusable($this->name, 'elle contient un blanc ou un signe qu\'une clé ne porte pas');
    }
}
