<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Agent;

use ArnaudMoncondhuy\Synapse\CallContext;
use ArnaudMoncondhuy\Synapse\Capability;
use ArnaudMoncondhuy\Synapse\Gateway\Gateway;
use ArnaudMoncondhuy\Synapse\Purpose;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\ModelCatalog\FallbackModelCatalog;
use Symfony\AI\Platform\ModelCatalog\ModelCatalogInterface;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Result\DeferredResult;
use Symfony\AI\Platform\Result\InMemoryRawResult;
use Symfony\AI\Platform\Result\StreamResult;

/**
 * La porte unique, vue comme une plateforme par une boucle d'agent que l'application tient
 * elle-même : chaque appel passe par la porte, se compte, et prend le modèle que les réglages
 * donnent à son usage.
 *
 * L'usage voyage dans les options de l'appel, sous {@see self::PURPOSE}, avec au besoin son
 * contexte sous {@see self::CONTEXT} et ce que le fournisseur doit savoir faire sous
 * {@see self::CAPABILITIES}. Le modèle que la boucle nomme est ignoré. Un appel demandé en flux
 * part en flux, sauf quand la porte ne compterait pas sa réponse entière : il part alors entier.
 *
 * ```php
 * $agent->call($messages, [
 *     GatewayPlatform::PURPOSE => AiPurpose::Chat,
 *     GatewayPlatform::CONTEXT => new CallContext(account: 'compte-7'),
 *     'stream' => true,
 * ]);
 * ```
 */
final readonly class GatewayPlatform implements PlatformInterface
{
    public const string PURPOSE = 'synapse_purpose';

    public const string CONTEXT = 'synapse_context';

    public const string CAPABILITIES = 'synapse_capabilities';

    public function __construct(
        private Gateway $gateway,
    ) {
    }

    public function invoke(string|Model $model, array|string|object $input, array $options = []): DeferredResult
    {
        $purpose = $options[self::PURPOSE] ?? null;

        if (!$purpose instanceof Purpose) {
            throw new \LogicException(\sprintf('Un appel par la porte nomme son usage dans l\'option « %s ».', self::PURPOSE));
        }

        $context = $options[self::CONTEXT] ?? new CallContext();

        if (!$context instanceof CallContext) {
            throw new \LogicException(\sprintf('L\'option « %s » porte un %s.', self::CONTEXT, CallContext::class));
        }

        /** @var list<Capability> $capabilities */
        $capabilities = array_values(array_filter((array) ($options[self::CAPABILITIES] ?? []), static fn (mixed $capability): bool => $capability instanceof Capability));
        $streamed = true === ($options['stream'] ?? false);
        unset($options[self::PURPOSE], $options[self::CONTEXT], $options[self::CAPABILITIES], $options['stream'], $options['model']);

        if ($streamed && $this->gateway->countsWhenStreamed($purpose, $capabilities)) {
            $stream = $this->gateway->stream($purpose, $input, $options, $context, $capabilities);

            // Un flux neuf, qui relit celui de la porte : la boucle y pose ses propres écouteurs, et
            // l'usage n'est relevé qu'une fois.
            $result = new StreamResult((static fn (): \Generator => yield from $stream->getContent())());
        } else {
            $result = $this->gateway->ask($purpose, $input, $options, $context, $capabilities);
        }

        return new DeferredResult(new ConvertedResult($result), new InMemoryRawResult());
    }

    public function getModelCatalog(): ModelCatalogInterface
    {
        return new FallbackModelCatalog();
    }
}
