<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Mcp\Client;

use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Le client MCP en HTTP « streamable » : du JSON-RPC envoyé en POST, une session ouverte par
 * `initialize` et suivie par l'en-tête `Mcp-Session-Id`, des réponses en JSON ou en flux
 * `text/event-stream`.
 *
 * Une session que le serveur a oubliée se rouvre une fois par échange, et une fois par liste
 * d'outils, dont la lecture entière a une durée bornée. Tout ce qui n'aboutit pas lève
 * {@see McpClientFailure}.
 *
 * @internal
 */
final class McpHttpClient
{
    public const string PROTOCOL = '2025-06-18';

    /** Le plus de pages de liste d'outils lues d'un serveur. */
    private const int PAGES = 20;

    /** Combien de secondes dure, au plus, la lecture de la liste entière. */
    private const float LISTING = 20.0;

    /** À partir de combien de caractères un morceau d'adresse ou d'en-tête peut être une clé. */
    private const int KEY_LENGTH = 8;

    /** @var array<string, array{id: ?string, protocol: string}> */
    private array $sessions = [];

    private int $requests = 0;

    public function __construct(
        private readonly HttpClientInterface $http,
        private readonly string $client = 'synapse',
        private readonly float $listing = self::LISTING,
    ) {
    }

    /**
     * Si cette adresse est une adresse HTTP que le client sait appeler.
     */
    public static function reachable(string $url): bool
    {
        return 1 === preg_match('#^https?://[^\s/]+#', $url);
    }

    /**
     * Les outils du serveur, tels qu'il les décrit.
     *
     * @param array<string, string> $headers
     *
     * @return list<array<string, mixed>>
     */
    public function listTools(RemoteServer $server, #[\SensitiveParameter] array $headers, string $session): array
    {
        $tools = [];
        $cursor = null;
        $pages = 0;
        $until = microtime(true) + $this->listing;
        $reopened = false;

        do {
            $result = $this->request($server, $headers, $session, 'tools/list', null === $cursor ? [] : ['cursor' => $cursor], $until, $reopened);

            foreach (\is_array($result['tools'] ?? null) ? $result['tools'] : [] as $tool) {
                if (\is_array($tool) && \is_string($tool['name'] ?? null)) {
                    /* @var array<string, mixed> $tool */
                    $tools[] = $tool;
                }
            }

            $cursor = \is_string($result['nextCursor'] ?? null) && '' !== $result['nextCursor'] ? $result['nextCursor'] : null;
        } while (null !== $cursor && ++$pages < self::PAGES);

        return $tools;
    }

    /**
     * Ce que l'outil rend : le résultat de `tools/call`, avec son contenu et son drapeau d'erreur. Un
     * résultat en erreur ne garde que son texte, sans l'adresse appelée ni les clés envoyées.
     *
     * @param array<string, string> $headers
     * @param array<string, mixed>  $arguments
     *
     * @return array<string, mixed>
     */
    public function callTool(RemoteServer $server, #[\SensitiveParameter] array $headers, string $session, string $tool, array $arguments): array
    {
        $result = $this->request($server, $headers, $session, 'tools/call', ['name' => $tool, 'arguments' => [] === $arguments ? new \stdClass() : $arguments]);

        if (true !== ($result['isError'] ?? false)) {
            return $result;
        }

        return ['content' => [['type' => 'text', 'text' => self::withoutKeys(RemoteMcpToolbox::textOf($result), $server->url, $headers)]], 'isError' => true];
    }

    /**
     * Oublie la session ouverte sous ce nom : le prochain échange en ouvre une neuve.
     */
    public function forget(string $session): void
    {
        unset($this->sessions[$session]);
    }

    /**
     * @param array<string, string> $headers
     * @param array<string, mixed>  $params
     * @param float|null            $until    l'instant où l'échange doit être fini, quand il est une étape d'un plus long
     * @param bool                  $reopened si la session a déjà été rouverte ; vrai au retour quand elle vient de l'être
     *
     * @return array<string, mixed>
     */
    private function request(RemoteServer $server, #[\SensitiveParameter] array $headers, string $session, string $method, array $params, ?float $until = null, bool &$reopened = false): array
    {
        $opened = $this->sessions[$session] ??= $this->initialize($server, $headers, $until);

        try {
            return $this->send($server, $headers, $opened, $method, $params, $until);
        } catch (ForgottenSession $forgotten) {
            unset($this->sessions[$session]);

            if ($reopened) {
                throw new McpClientFailure('Le serveur MCP oublie sa session à chaque page de sa liste.', previous: $forgotten);
            }

            $reopened = true;
            $this->sessions[$session] = $this->initialize($server, $headers, $until);
        }

        try {
            return $this->send($server, $headers, $this->sessions[$session], $method, $params, $until);
        } catch (ForgottenSession $forgotten) {
            unset($this->sessions[$session]);

            throw new McpClientFailure('Le serveur MCP oublie la session qu\'il vient d\'ouvrir.', previous: $forgotten);
        }
    }

    /**
     * @param array<string, string> $headers
     *
     * @return array{id: ?string, protocol: string}
     */
    private function initialize(RemoteServer $server, #[\SensitiveParameter] array $headers, ?float $until): array
    {
        $id = ++$this->requests;
        $response = $this->post($server, $headers, null, self::PROTOCOL, [
            'jsonrpc' => '2.0',
            'id' => $id,
            'method' => 'initialize',
            'params' => [
                'protocolVersion' => self::PROTOCOL,
                'capabilities' => new \stdClass(),
                'clientInfo' => ['name' => $this->client, 'version' => '1.0'],
            ],
        ], $until);

        $result = $this->resultOf($response, $id, null, $server->url, $headers);
        $session = $response->getHeaders(false)['mcp-session-id'][0] ?? null;
        $opened = [
            'id' => \is_string($session) && '' !== $session ? $session : null,
            'protocol' => \is_string($result['protocolVersion'] ?? null) ? $result['protocolVersion'] : self::PROTOCOL,
        ];

        try {
            $this->post($server, $headers, $opened['id'], $opened['protocol'], ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], $until)->getStatusCode();
        } catch (ExceptionInterface $failure) {
            throw self::unreachable('Le serveur MCP ne répond pas', $failure, $server->url, $headers);
        }

        return $opened;
    }

    /**
     * @param array<string, string>                $headers
     * @param array{id: ?string, protocol: string} $session
     * @param array<string, mixed>                 $params
     *
     * @return array<string, mixed>
     */
    private function send(RemoteServer $server, #[\SensitiveParameter] array $headers, array $session, string $method, array $params, ?float $until): array
    {
        $id = ++$this->requests;
        $response = $this->post($server, $headers, $session['id'], $session['protocol'], [
            'jsonrpc' => '2.0',
            'id' => $id,
            'method' => $method,
            'params' => [] === $params ? new \stdClass() : $params,
        ], $until);

        return $this->resultOf($response, $id, $session['id'], $server->url, $headers);
    }

    /**
     * @param array<string, string> $headers
     * @param array<string, mixed>  $message
     */
    private function post(RemoteServer $server, #[\SensitiveParameter] array $headers, ?string $session, string $protocol, array $message, ?float $until): ResponseInterface
    {
        if (!self::reachable($server->url)) {
            throw new McpClientFailure(\sprintf('L\'adresse du serveur MCP « %s » ne commence ni par https:// ni par http:// : il n\'est pas appelé.', $server->name));
        }

        $left = null === $until ? $server->timeout : min($server->timeout, $until - microtime(true));

        if ($left <= 0) {
            throw new McpClientFailure(\sprintf('Le serveur MCP « %s » met trop de temps à donner ses outils.', $server->name), McpClientFailure::UNREACHABLE);
        }

        $sent = ['Accept' => 'application/json, text/event-stream', 'Content-Type' => 'application/json', 'MCP-Protocol-Version' => $protocol, ...$headers];

        if (null !== $session) {
            $sent['Mcp-Session-Id'] = $session;
        }

        try {
            $response = $this->http->request('POST', $server->url, [
                'headers' => $sent,
                'body' => json_encode($message, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE),
                'timeout' => $left,
                'max_duration' => $left,
                'max_redirects' => 0,
                ...(null === $server->most ? [] : ['buffer' => false]),
            ]);

            return null === $server->most ? $response : new BoundedResponse($this->http, $response, $server->most);
        } catch (ExceptionInterface|\JsonException $failure) {
            throw self::unreachable(\sprintf('Le serveur MCP « %s » n\'a pas pu être appelé', $server->name), $failure, $server->url, $headers);
        }
    }

    /**
     * La panne d'un serveur qu'on n'a pas pu joindre, sans l'erreur d'origine : une adresse peut
     * porter une clé, et il n'en reste que le nom du serveur.
     *
     * @param array<string, string> $headers
     */
    private static function unreachable(string $what, #[\SensitiveParameter] \Throwable $failure, #[\SensitiveParameter] string $url, #[\SensitiveParameter] array $headers): McpClientFailure
    {
        return new McpClientFailure($what.' : '.self::withoutKeys($failure->getMessage(), $url, $headers), McpClientFailure::UNREACHABLE);
    }

    /**
     * Un texte dont chaque adresse ne garde que le nom de son serveur, et où rien ne reste du chemin
     * ni des paramètres de l'adresse appelée, ni de la valeur d'un en-tête envoyé, même cités seuls.
     *
     * @param array<string, string> $headers
     */
    private static function withoutKeys(#[\SensitiveParameter] string $text, #[\SensitiveParameter] string $url, #[\SensitiveParameter] array $headers): string
    {
        $escaped = static fn (string $part): string => str_replace('/', '\/', $part);
        $server = preg_replace('/\s.*$/s', '', $url) ?? '';
        $text = str_replace([$url, $escaped($url)], $server, $text);
        $text = preg_replace('#(https?://)(?:[^\s<>/?\#]*@)?([^\s"<>/?\#@]*)[^\s<>]*?("?[.,;:)]{0,3})(?=[\s<>]|$)#i', '$1$2$3', $text) ?? '…';

        $parts = array_unique([...self::privateParts($url), ...self::keysIn(array_values($headers))]);
        usort($parts, static fn (string $a, string $b): int => \strlen($b) <=> \strlen($a));

        if ([] === $parts) {
            return $text;
        }

        // Un chemin ne se cherche pas après une barre, ni rien dans le nom du serveur : « //mcp.exemple » n'est pas « /mcp ».
        $escape = static fn (string $part): string => (str_starts_with($part, '/') ? '(?<!/)(?<!/\\\\)' : '').str_replace('/', '\\\\?/', preg_quote($part, '~'));
        $host = preg_replace('#^https?://(?:[^/?\#]*@)?([^/?\#]*).*$#is', '$1', $url) ?? '';
        $kept = '' === $host ? '' : '(?<![\w.-])'.preg_quote($host, '~').'(?![\w-]|\.\w)(*SKIP)(*FAIL)|';

        return preg_replace('~'.$kept.implode('|', array_map($escape, $parts)).'~i', '…', $text) ?? '…';
    }

    /**
     * Ce qu'une adresse porte en plus du nom de son serveur : son chemin et ses paramètres, ensemble,
     * puis à part, son mot de passe, et chaque morceau assez long pour être une clé.
     *
     * @return list<string>
     */
    private static function privateParts(#[\SensitiveParameter] string $url): array
    {
        if (1 !== preg_match('~^https?://(?:([^/?#]*)@)?[^/?#]*(([^?#]*)(?:\?([^#]*))?(?:#(.*))?)$~is', $url, $address)) {
            return [];
        }

        [, $account, $after, $path, $query, $fragment] = $address + array_fill(0, 6, '');
        [$user, $password] = explode(':', $account, 2) + [1 => ''];
        $values = [$user, $fragment, ...explode('/', $path)];

        foreach (explode('&', $query) as $parameter) {
            $pair = explode('=', $parameter, 2);
            $values[] = $pair[1] ?? $pair[0];
        }

        $parts = [$after, $path.('' === $query ? '' : '?'.$query), $path, $query, $password, rawurldecode($password)];

        return [...array_values(array_filter($parts, static fn (string $part): bool => \strlen($part) > 1)), ...self::keysIn($values)];
    }

    /**
     * Ce qui, dans ces valeurs, est assez long pour être une clé : chacune entière, et chaque mot
     * qu'elle porte, car une clé peut en suivre un autre (« token:clé », « Bearer clé »).
     *
     * @param list<string> $values
     *
     * @return list<string>
     */
    private static function keysIn(#[\SensitiveParameter] array $values): array
    {
        $keys = [];

        foreach ($values as $value) {
            $decoded = rawurldecode($value);
            $words = [...preg_split('/[;\s]+/', $value.' '.$decoded) ?: [], ...preg_split('/[=:;+\s]+/', $value.' '.$decoded) ?: []];
            $keys = [...$keys, trim($value), $decoded, urldecode($value), ...$words];
        }

        return array_values(array_filter($keys, static fn (string $key): bool => \strlen($key) >= self::KEY_LENGTH));
    }

    /**
     * @param array<string, string> $headers
     *
     * @return array<string, mixed>
     */
    private function resultOf(ResponseInterface $response, int $id, ?string $session, #[\SensitiveParameter] string $url, #[\SensitiveParameter] array $headers): array
    {
        try {
            $status = $response->getStatusCode();

            if (404 === $status && null !== $session) {
                throw new ForgottenSession();
            }

            if (401 === $status || 403 === $status) {
                throw new McpClientFailure(\sprintf('Le serveur MCP refuse l\'accès (HTTP %d) : les en-têtes de l\'application ne l\'ouvrent pas.', $status), 401 === $status ? McpClientFailure::DENIED : McpClientFailure::FORBIDDEN);
            }

            if ($status >= 300) {
                throw new McpClientFailure(\sprintf('Le serveur MCP a répondu HTTP %d.', $status));
            }

            $type = strtolower($response->getHeaders(false)['content-type'][0] ?? '');
            $body = $response->getContent(false);
        } catch (ExceptionInterface $failure) {
            throw self::unreachable('Le serveur MCP ne répond pas', $failure, $url, $headers);
        }

        $message = str_contains($type, 'text/event-stream') ? self::fromStream($body, $id) : self::decode($body);

        if (null === $message || ($message['id'] ?? null) !== $id) {
            throw new McpClientFailure('Le serveur MCP n\'a pas donné de réponse à la demande.');
        }

        if (\is_array($message['error'] ?? null)) {
            $error = $message['error'];

            throw new McpClientFailure(\sprintf('Le serveur MCP a répondu par l\'erreur %s : %s', \is_int($error['code'] ?? null) ? $error['code'] : '?', \is_string($error['message'] ?? null) ? self::withoutKeys($error['message'], $url, $headers) : '…'));
        }

        if (!\is_array($message['result'] ?? null)) {
            throw new McpClientFailure('Le serveur MCP a donné une réponse sans résultat.');
        }

        /* @var array<string, mixed> */
        return $message['result'];
    }

    /**
     * Le message de réponse à cette demande, parmi les événements d'un flux.
     *
     * @return array<mixed>|null
     */
    private static function fromStream(string $body, int $id): ?array
    {
        foreach (preg_split('/\r?\n\r?\n/', str_replace("\r\n", "\n", $body)) ?: [] as $event) {
            $data = [];

            foreach (explode("\n", $event) as $line) {
                if (str_starts_with($line, 'data:')) {
                    $data[] = ltrim(substr($line, 5), ' ');
                }
            }

            $message = [] === $data ? null : self::decode(implode("\n", $data));

            if (null !== $message && ($message['id'] ?? null) === $id) {
                return $message;
            }
        }

        return null;
    }

    /**
     * @return array<mixed>|null
     */
    private static function decode(string $json): ?array
    {
        try {
            $decoded = json_decode($json, true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        return \is_array($decoded) ? $decoded : null;
    }
}
