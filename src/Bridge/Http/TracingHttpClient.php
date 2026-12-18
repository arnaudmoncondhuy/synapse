<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Http;

use ArnaudMoncondhuy\Synapse\Gateway\Tracer;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\HttpClient\ResponseStreamInterface;

/**
 * Un client HTTP qui confie à la trace de l'appel en cours le corps de chaque demande, et une
 * copie de sa réponse. La réponse n'en est ni retardée ni changée : une réponse en flux continue
 * d'arriver morceau par morceau, et sa copie se lit une fois l'appel terminé.
 *
 * Les en-têtes ne sont jamais relevés : c'est là que voyagent les clés.
 */
final readonly class TracingHttpClient implements HttpClientInterface
{
    public function __construct(
        private HttpClientInterface $client,
        private Tracer $tracer,
    ) {
    }

    /**
     * @param array<string, mixed> $options
     */
    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        $draft = $this->tracer->current();

        if (null === $draft) {
            return $this->client->request($method, $url, $options);
        }

        $response = $this->client->request($method, $url, ['buffer' => true] + $options);
        $body = $options['json'] ?? $options['body'] ?? null;
        $draft->request = match (true) {
            \is_string($body) => $body,
            \is_array($body) => json_encode($body, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE) ?: null,
            default => null,
        };
        $draft->response = $response;

        return $response;
    }

    public function stream(ResponseInterface|iterable $responses, ?float $timeout = null): ResponseStreamInterface
    {
        return $this->client->stream($responses, $timeout);
    }

    /**
     * @param array<string, mixed> $options
     */
    public function withOptions(array $options): static
    {
        return new self($this->client->withOptions($options), $this->tracer);
    }
}
