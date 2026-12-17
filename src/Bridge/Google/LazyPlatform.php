<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Google;

use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\ModelCatalog\ModelCatalogInterface;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Result\DeferredResult;

/**
 * Une plateforme préparée au premier appel seulement : une porte qu'aucun modèle n'emprunte ne
 * demande pas ce qu'il faut pour l'ouvrir.
 */
final class LazyPlatform implements PlatformInterface
{
    private ?PlatformInterface $platform = null;

    /**
     * @param \Closure(): PlatformInterface $prepare
     */
    public function __construct(private readonly \Closure $prepare)
    {
    }

    public function invoke(string|Model $model, array|string|object $input, array $options = []): DeferredResult
    {
        return $this->platform()->invoke($model, $input, $options);
    }

    public function getModelCatalog(): ModelCatalogInterface
    {
        return $this->platform()->getModelCatalog();
    }

    private function platform(): PlatformInterface
    {
        return $this->platform ??= ($this->prepare)();
    }
}
