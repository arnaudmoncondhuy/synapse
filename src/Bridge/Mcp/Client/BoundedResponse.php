<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Mcp\Client;

use Symfony\Component\HttpClient\Exception\JsonException;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Une réponse dont le corps se lit morceau par morceau, et s'arrête dès qu'il dépasse sa borne : un
 * serveur ne remplit pas la mémoire. Une réponse d'erreur se lit comme une autre ; c'est à qui
 * l'a demandée de regarder son code.
 *
 * @internal
 */
final class BoundedResponse implements ResponseInterface
{
    private ?string $content = null;

    public function __construct(
        private readonly HttpClientInterface $client,
        private readonly ResponseInterface $response,
        private readonly int $most,
    ) {
    }

    public function getStatusCode(): int
    {
        return $this->response->getStatusCode();
    }

    public function getHeaders(bool $throw = true): array
    {
        return $this->response->getHeaders(false);
    }

    public function getContent(bool $throw = true): string
    {
        if (null !== $this->content) {
            return $this->content;
        }

        $content = '';

        foreach ($this->client->stream($this->response) as $chunk) {
            if ($chunk->isTimeout()) {
                $this->response->cancel();

                throw new TransportException('Le serveur a cessé de répondre.');
            }

            $content .= $chunk->getContent();

            if (\strlen($content) > $this->most) {
                $this->response->cancel();

                throw new TransportException(\sprintf('La réponse dépasse %d octets.', $this->most));
            }
        }

        return $this->content = $content;
    }

    /**
     * @return array<mixed>
     */
    public function toArray(bool $throw = true): array
    {
        $decoded = json_decode($this->getContent(false), true, 64);

        if (!\is_array($decoded)) {
            throw new JsonException('La réponse n\'est pas un objet JSON.');
        }

        return $decoded;
    }

    public function cancel(): void
    {
        $this->response->cancel();
    }

    public function getInfo(?string $type = null): mixed
    {
        return $this->response->getInfo($type);
    }
}
