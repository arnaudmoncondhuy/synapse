<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Mcp\Client;

use ArnaudMoncondhuy\Synapse\AddedServerRefused;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\HttpClient\ResponseStreamInterface;

/**
 * Le client HTTP des adresses qui viennent d'une personne ou d'un serveur : chacune passe par
 * {@see AddressGuard}, l'échange se connecte à l'adresse IP vérifiée et à aucune autre, ne suit
 * aucune redirection, ne passe par aucun mandataire (qui résoudrait le nom lui-même), et lit une
 * réponse bornée en taille et en durée.
 *
 * @internal
 */
final readonly class GuardedHttpClient implements HttpClientInterface
{
    /**
     * @param int   $most     la plus grande réponse lue, en octets
     * @param float $seconds  le plus long qu'un échange dure
     * @param bool  $internal faux pour refuser aussi les adresses internes que l'application ouvre
     */
    public function __construct(
        private HttpClientInterface $client,
        private AddressGuard $guard,
        private int $most = 2_000_000,
        private float $seconds = 10.0,
        private bool $internal = true,
    ) {
    }

    /**
     * Le client des adresses qu'un serveur donne : elles ne mènent sur le réseau de l'application que
     * si le serveur lui-même y est déjà.
     */
    public function fromServer(string $server): self
    {
        return new self($this->client, $this->guard, $this->most, $this->seconds, $this->internal && $this->guard->opened($server));
    }

    /**
     * @param array<string, mixed> $options
     */
    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        try {
            $target = $this->guard->check($url, $this->internal);
        } catch (AddedServerRefused $refused) {
            throw new TransportException($refused->getMessage(), 0, $refused);
        }

        $seconds = min($this->seconds, \is_float($options['max_duration'] ?? null) ? $options['max_duration'] : $this->seconds);

        return new BoundedResponse($this->client, $this->client->request($method, $url, [
            ...$options,
            'headers' => ['Accept-Encoding' => 'identity', ...(\is_array($options['headers'] ?? null) ? $options['headers'] : [])],
            'resolve' => trim($target['host'], '[]') === $target['ip'] ? [] : [$target['host'] => $target['ip']],
            'max_redirects' => 0,
            'no_proxy' => '*',
            'timeout' => $seconds,
            'max_duration' => $seconds,
            'buffer' => false,
        ]), $this->most);
    }

    public function stream(ResponseInterface|iterable $responses, ?float $timeout = null): ResponseStreamInterface
    {
        throw new \LogicException('Une réponse bornée se lit par son contenu.');
    }

    /**
     * @param array<string, mixed> $options
     */
    public function withOptions(array $options): static
    {
        throw new \LogicException('Le client des adresses ajoutées ne se règle pas.');
    }
}
