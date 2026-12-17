<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Http;

use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\HttpClient\ResponseStreamInterface;

/**
 * Le client HTTP d'une plateforme, qui bat pendant qu'il attend le modèle.
 *
 * Un fournisseur qui ne répond qu'une fois sa réponse prête peut laisser la connexion une minute
 * sans un octet. Le client relève pourtant l'avancement de l'échange à peu près chaque seconde,
 * même quand rien n'arrive, et chaque relevé devient un battement ({@see Pulse}). Ce qu'une requête
 * demandait déjà à chaque relevé est appelé d'abord, tel quel.
 */
final readonly class PulsingHttpClient implements HttpClientInterface
{
    public function __construct(
        private HttpClientInterface $client,
        private Pulse $pulse,
    ) {
    }

    /**
     * @param array<string, mixed> $options
     */
    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        $before = $options['on_progress'] ?? null;
        $pulse = $this->pulse;

        $options['on_progress'] = static function (int $downloaded, int $size, array $info) use ($before, $pulse): void {
            if (\is_callable($before)) {
                $before($downloaded, $size, $info);
            }

            $pulse->beat();
        };

        return $this->client->request($method, $url, $options);
    }

    public function stream(ResponseInterface|iterable $responses, ?float $timeout = null): ResponseStreamInterface
    {
        return $this->client->stream($responses, $timeout);
    }

    /**
     * Une copie réglée autrement, qui bat de même : la plateforme en réclame une pour y poser son
     * jeton, et c'est elle qu'elle garde.
     *
     * @param array<string, mixed> $options
     */
    public function withOptions(array $options): static
    {
        return new self($this->client->withOptions($options), $this->pulse);
    }
}
