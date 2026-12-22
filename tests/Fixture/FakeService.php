<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Fixture;

use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Un service extérieur entier, pour les serveurs MCP qu'une personne ajoute : son serveur MCP, et
 * son serveur OAuth avec découverte, inscription, code, jeton et renouvellement. Il vérifie ce
 * qu'on lui envoie comme le ferait un vrai.
 */
final class FakeService
{
    public const string ORIGIN = 'https://maison.example';

    /** @var list<string> les en-têtes qui ouvrent le serveur ; vide, il est ouvert à tous */
    public array $keys = [];

    public bool $oauth = false;

    public bool $registers = true;

    public bool $down = false;

    public bool $tokenDown = false;

    public bool $refusesRefresh = false;

    /** @var array<string, mixed> ce qui remplace la description du serveur OAuth */
    public array $metadata = [];

    /** @var array<string, mixed> ce qui remplace celle de la ressource */
    public array $resource = [];

    /** @var list<array<string, mixed>> */
    public array $tools = [
        ['name' => 'read_lights', 'description' => 'Lit les lampes.', 'inputSchema' => ['type' => 'object', 'properties' => []], 'annotations' => ['readOnlyHint' => true]],
        ['name' => 'switch_light', 'title' => 'Allumer une lampe', 'description' => 'Allume.', 'inputSchema' => ['type' => 'object', 'properties' => ['room' => ['type' => 'string', 'description' => 'La pièce.']]]],
    ];

    public string $answer = 'Salon : allumé.';

    /** @var list<array{method: string, url: string, headers: list<string>, body: string, options: array<string, mixed>}> */
    public array $requests = [];

    /** @var list<array<string, string>> les demandes au point de jeton */
    public array $grants = [];

    /** @var array{challenge: string, redirect: string, resource: string}|null l'accord donné par la personne */
    private ?array $consent = null;

    private int $given = 0;

    private ?string $refresh = null;

    /**
     * @param array<string, mixed> $options
     */
    public function __invoke(string $method, string $url, array $options): MockResponse
    {
        $body = \is_string($options['body'] ?? null) ? $options['body'] : '';
        /** @var list<string> $headers */
        $headers = $options['headers'] ?? [];
        $this->requests[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body, 'options' => $options];

        if ($this->down) {
            return new MockResponse('', ['http_code' => 503]);
        }

        return match ((string) parse_url($url, \PHP_URL_PATH)) {
            '/mcp' => $this->mcp($headers, $body),
            '/.well-known/oauth-protected-resource/mcp' => $this->oauth ? self::json($this->resource + ['resource' => self::ORIGIN.'/mcp', 'authorization_servers' => [self::ORIGIN], 'scopes_supported' => ['maison']]) : self::nothing(),
            '/.well-known/oauth-authorization-server' => $this->oauth ? self::json($this->metadata + [
                'issuer' => self::ORIGIN,
                'authorization_endpoint' => self::ORIGIN.'/authorize',
                'token_endpoint' => self::ORIGIN.'/token',
                'code_challenge_methods_supported' => ['S256'],
                'token_endpoint_auth_methods_supported' => ['none', 'client_secret_basic'],
                'authorization_response_iss_parameter_supported' => true,
            ] + ($this->registers ? ['registration_endpoint' => self::ORIGIN.'/register'] : [])) : self::nothing(),
            '/register' => self::json(['client_id' => 'client-inscrit', 'token_endpoint_auth_method' => 'none'], 201),
            '/token' => $this->token($headers, $body),
            default => self::nothing(),
        };
    }

    /**
     * La personne donne son accord à cette adresse : le service la renvoie avec un code.
     *
     * @return array<string, string>
     */
    public function consent(string $authorization): array
    {
        $asked = self::fields((string) parse_url($authorization, \PHP_URL_QUERY));
        $this->consent = ['challenge' => $asked['code_challenge'], 'redirect' => $asked['redirect_uri'], 'resource' => $asked['resource']];

        return ['state' => $asked['state'], 'code' => 'code-donne', 'iss' => self::ORIGIN];
    }

    /**
     * @return list<string>
     */
    public function called(string $rpc): array
    {
        return array_values(array_map(static fn (array $request): string => implode("\n", $request['headers']), array_filter($this->requests, static fn (array $request): bool => str_contains($request['body'], '"method":"'.$rpc.'"'))));
    }

    /**
     * @param list<string> $headers
     */
    private function mcp(array $headers, string $body): MockResponse
    {
        if (([] !== $this->keys || $this->oauth) && [] === array_intersect($this->keys, $headers)) {
            return new MockResponse('', ['http_code' => 401, 'response_headers' => $this->oauth ? ['WWW-Authenticate: Bearer resource_metadata="'.self::ORIGIN.'/.well-known/oauth-protected-resource/mcp"'] : []]);
        }

        $message = json_decode($body, true);
        \assert(\is_array($message));

        return match ($message['method']) {
            'initialize' => self::json(['jsonrpc' => '2.0', 'id' => $message['id'], 'result' => ['protocolVersion' => '2025-06-18', 'capabilities' => ['tools' => new \stdClass()]]]),
            'notifications/initialized' => new MockResponse('', ['http_code' => 202]),
            'tools/list' => self::json(['jsonrpc' => '2.0', 'id' => $message['id'], 'result' => ['tools' => $this->tools]]),
            default => self::json(['jsonrpc' => '2.0', 'id' => $message['id'], 'result' => ['content' => [['type' => 'text', 'text' => $this->answer]]]]),
        };
    }

    /**
     * @param list<string> $headers
     */
    private function token(array $headers, string $body): MockResponse
    {
        $asked = self::fields($body);
        $this->grants[] = $asked + ['authorization' => implode('', preg_grep('/^Authorization:/', $headers) ?: [])];

        if ($this->tokenDown) {
            return new MockResponse('', ['http_code' => 503]);
        }

        $granted = match ($asked['grant_type'] ?? '') {
            'authorization_code' => null !== $this->consent
                && 'code-donne' === $asked['code']
                && $asked['redirect_uri'] === $this->consent['redirect']
                && $asked['resource'] === $this->consent['resource']
                && rtrim(strtr(base64_encode(hash('sha256', $asked['code_verifier'], true)), '+/', '-_'), '=') === $this->consent['challenge'],
            'refresh_token' => !$this->refusesRefresh && $asked['refresh_token'] === $this->refresh,
            default => false,
        };

        if (!$granted) {
            return self::json(['error' => 'invalid_grant', 'error_description' => 'TEXTE-DU-SERVICE'], 400);
        }

        $this->consent = null;
        $number = ++$this->given;
        $this->refresh = 'renouvellement-'.$number;
        $this->keys = ['Authorization: Bearer jeton-'.$number];

        return self::json(['access_token' => 'jeton-'.$number, 'token_type' => 'Bearer', 'expires_in' => 3600, 'refresh_token' => $this->refresh]);
    }

    /**
     * @return array<string, string>
     */
    private static function fields(string $query): array
    {
        $fields = [];

        foreach (explode('&', $query) as $pair) {
            [$name, $value] = [...explode('=', $pair, 2), ''];
            $fields[urldecode($name)] = urldecode($value);
        }

        return $fields;
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function json(array $data, int $status = 200): MockResponse
    {
        return new MockResponse((string) json_encode($data), ['http_code' => $status, 'response_headers' => ['Content-Type: application/json']]);
    }

    private static function nothing(): MockResponse
    {
        return new MockResponse('', ['http_code' => 404]);
    }
}
