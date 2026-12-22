<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Mcp;

use ArnaudMoncondhuy\Synapse\AddedServer;
use ArnaudMoncondhuy\Synapse\AddedServerRefused;
use ArnaudMoncondhuy\Synapse\AddedServers;
use ArnaudMoncondhuy\Synapse\AddedServerState;
use ArnaudMoncondhuy\Synapse\Agent\RemoteTool;
use ArnaudMoncondhuy\Synapse\Bridge\Mcp\Client\AddedServerKeys;
use ArnaudMoncondhuy\Synapse\Bridge\Mcp\Client\AddressGuard;
use ArnaudMoncondhuy\Synapse\Bridge\Mcp\Client\McpClientFailure;
use ArnaudMoncondhuy\Synapse\Bridge\Mcp\Client\McpHttpClient;
use ArnaudMoncondhuy\Synapse\Bridge\Mcp\Client\OauthClient;
use ArnaudMoncondhuy\Synapse\Bridge\Mcp\Client\RemoteMcpToolbox;
use ArnaudMoncondhuy\Synapse\Bridge\Mcp\Client\RemoteServer;
use ArnaudMoncondhuy\Synapse\Fence;
use ArnaudMoncondhuy\Synapse\ToolChoices;
use Psr\Clock\ClockInterface;
use Symfony\AI\Platform\Tool\Tool;
use Symfony\Component\Uid\Uuid;

/**
 * Les serveurs MCP qu'une personne ajoute pour elle : les ajouter, les connecter par une clé ou par
 * OAuth, les essayer, les lister, les retirer. L'application en fait l'écran.
 *
 * Tout s'y demande pour un compte, celui de la personne connectée, et ce qui est à un autre n'existe
 * pas. Ce qui n'aboutit pas lève {@see AddedServerRefused}, dont le message se montre tel quel. Une
 * clé donnée n'est jamais rendue.
 *
 * @phpstan-import-type Oauth from AddedServerKeys
 */
final readonly class ServerConnections
{
    private const int TITLE_LENGTH = 60;

    /** Combien de secondes la personne a pour donner son accord chez le service. */
    private const int CONSENT_FOR = 900;

    /** Les en-têtes que l'échange pose lui-même, ou qui changeraient où il va. */
    private const array RESERVED = ['host', 'content-length', 'content-type', 'content-encoding', 'transfer-encoding', 'connection', 'upgrade', 'te', 'trailer', 'expect', 'accept', 'accept-encoding', 'proxy-authorization', 'mcp-session-id', 'mcp-protocol-version'];

    private const array PLAIN = ['à' => 'a', 'â' => 'a', 'ä' => 'a', 'ç' => 'c', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e', 'î' => 'i', 'ï' => 'i', 'ô' => 'o', 'ö' => 'o', 'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'œ' => 'oe', 'æ' => 'ae'];

    /**
     * @param int    $most        combien de serveurs une personne peut ajouter
     * @param string $application le nom sous lequel l'application se présente aux services
     */
    public function __construct(
        private AddedServers $servers,
        private AddedServerKeys $keys,
        private AddressGuard $guard,
        private McpHttpClient $client,
        private OauthClient $oauth,
        private ToolChoices $choices,
        private ClockInterface $clock,
        private int $most = 20,
        private string $application = 'Synapse',
    ) {
    }

    /**
     * @return list<ServerConnection>
     */
    public function of(string $account): array
    {
        return array_map(ServerConnection::of(...), $this->servers->of($account));
    }

    /**
     * Ajoute un serveur, sans l'appeler encore : il reste à le connecter.
     *
     * @throws AddedServerRefused
     */
    public function add(string $account, string $title, #[\SensitiveParameter] string $url): ServerConnection
    {
        $title = mb_scrub(trim((string) preg_replace('/[\s\p{C}\[\]]+/u', ' ', Fence::clean($title))));

        if ('' === $title || mb_strlen($title) > self::TITLE_LENGTH) {
            throw new AddedServerRefused(AddedServerRefused::INVALID, \sprintf('Le nom du service compte de 1 à %d caractères.', self::TITLE_LENGTH));
        }

        $url = trim($url);
        $this->guard->check($url);
        $known = $this->servers->of($account);

        if (\count($known) >= $this->most) {
            throw new AddedServerRefused(AddedServerRefused::TOO_MANY, \sprintf('Pas plus de %d services : il faut en retirer un d\'abord.', $this->most));
        }

        $id = Uuid::v7()->toRfc4122();
        $server = new AddedServer($id, $account, self::slug($title, array_map(static fn (AddedServer $one): string => $one->slug, $known)), $title, AddressGuard::shown($url), AddedServerState::Waiting, $this->keys->sealed($account, $id, ['url' => $url]), \DateTimeImmutable::createFromInterface($this->clock->now()));
        $this->servers->add($server);

        return ServerConnection::of($server);
    }

    /**
     * Connecte un serveur par une clé, et l'essaie. Dans l'en-tête `Authorization`, une clé seule
     * part comme un jeton porteur.
     *
     * @throws AddedServerRefused
     */
    public function useKey(string $account, string $id, #[\SensitiveParameter] string $key, string $header = 'Authorization'): ServerCheck
    {
        [$server, $secrets] = $this->own($account, $id);
        $key = trim($key);

        if (1 !== preg_match('/^[\x20-\x7E]{1,8192}$/', $key)) {
            throw new AddedServerRefused(AddedServerRefused::INVALID, 'Cette clé est vide ou contient un caractère qu\'une clé n\'a pas.');
        }

        if (1 !== preg_match('/^[A-Za-z][A-Za-z0-9-]{0,63}$/', $header) || \in_array(strtolower($header), self::RESERVED, true)) {
            throw new AddedServerRefused(AddedServerRefused::INVALID, 'Une clé ne part pas sous ce nom d\'en-tête.');
        }

        $value = 'authorization' === strtolower($header) && !str_contains($key, ' ') ? 'Bearer '.$key : $key;

        return $this->tried($this->saved($server, ['url' => $secrets['url'], 'key' => ['name' => $header, 'value' => $value]]));
    }

    /**
     * Commence une connexion par OAuth : rend l'adresse où envoyer la personne, qui y donne son
     * accord, puis revient à `$callback` avec un `code` et un `state`, à passer à {@see complete()}.
     *
     * Sans identifiant de client, l'application s'inscrit seule quand le service le permet ; sinon,
     * {@see AddedServerRefused::CLIENT_NEEDED} : l'identifiant et le secret se demandent à la personne.
     * La connexion en place, s'il y en a une, sert jusqu'au retour.
     *
     * @throws AddedServerRefused
     */
    public function authorize(string $account, string $id, string $callback, ?string $client = null, #[\SensitiveParameter] ?string $secret = null): string
    {
        [$server, $secrets] = $this->own($account, $id);

        if (null === AddressGuard::parts($callback)) {
            throw new \InvalidArgumentException('L\'adresse de retour d\'une connexion est une adresse web complète.');
        }

        $found = $this->oauth->discover($secrets['url']);
        $client = null === $client ? '' : trim($client);
        $secret = null === $secret ? '' : trim($secret);

        if (1 === preg_match('/[^\x20-\x7E]/', $client.$secret) || \strlen($client.$secret) > 8192) {
            throw new AddedServerRefused(AddedServerRefused::INVALID, 'Cet identifiant ou ce secret contient un caractère qu\'il ne peut pas avoir.');
        }

        $known = '' === $client
            ? $this->oauth->register($secrets['url'], $found, $this->application, $callback)
            : ['id' => $client, 'secret' => '' === $secret ? null : $secret, 'method' => '' === $secret ? 'none' : (\in_array('client_secret_basic', $found->methods, true) ? 'client_secret_basic' : 'client_secret_post')];

        $state = bin2hex(random_bytes(24));
        $verifier = bin2hex(random_bytes(32));
        $pending = [
            'state' => hash('sha256', $state),
            'verifier' => $verifier,
            'callback' => $callback,
            'until' => $this->clock->now()->getTimestamp() + self::CONSENT_FOR,
            'client' => $known,
            'endpoint' => $found->tokenEndpoint,
            'resource' => $found->resource,
            'issuer' => $found->issuer,
            'signs' => $found->signs,
        ];
        $this->keys->change($server, fn (AddedServer $now, array $kept): AddedServer => $now->with($now->state, $this->keys->sealed($account, $id, ['pending' => $pending] + $kept), $now->connectedAt))
            ?? throw self::unknown();

        return OauthClient::authorizationUrl($found, $known['id'], $callback, $state, $verifier);
    }

    /**
     * Finit une connexion par OAuth au retour de la personne, puis essaie le serveur. Le compte est
     * celui de la session qui reçoit ce retour, jamais une valeur de l'adresse : une connexion
     * commencée par un autre ne se finit pas ici. Un retour ne sert qu'une fois.
     *
     * @param string|null $issuer le paramètre `iss` du retour, s'il y est
     *
     * @throws AddedServerRefused
     */
    public function complete(string $account, #[\SensitiveParameter] string $state, #[\SensitiveParameter] string $code, ?string $issuer = null): ServerCheck
    {
        foreach ($this->servers->of($account) as $server) {
            $pending = $this->keys->secrets($server)['pending'] ?? null;

            if (null === $pending || !hash_equals($pending['state'], hash('sha256', $state))) {
                continue;
            }

            $mine = false;
            $taken = $this->keys->change($server, function (AddedServer $now, array $kept) use ($pending, &$mine): ?AddedServer {
                $mine = ($kept['pending']['state'] ?? null) === $pending['state'];
                unset($kept['pending']);

                return $mine ? $now->with($now->state, $this->keys->sealed($now->account, $now->id, $kept), $now->connectedAt) : null;
            });

            if (null === $taken || !$mine || $pending['until'] < $this->clock->now()->getTimestamp()) {
                break;
            }

            if ((null !== $issuer || $pending['signs']) && rtrim((string) $issuer, '/') !== rtrim($pending['issuer'], '/')) {
                throw new AddedServerRefused(AddedServerRefused::DENIED, 'Ce retour ne vient pas du service attendu : la connexion n\'est pas faite.');
            }

            $url = $this->keys->secrets($taken)['url'] ?? '';
            $token = $this->oauth->token($url, $pending['endpoint'], ['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $pending['callback'], 'code_verifier' => $pending['verifier']], $pending['client'], $pending['resource']);

            return $this->tried($this->saved($taken, ['url' => $url, 'oauth' => $this->keys->oauthOf($pending['client'], $pending['endpoint'], $pending['resource'], $token)]));
        }

        throw new AddedServerRefused(AddedServerRefused::STALE, 'Cette connexion n\'est plus en attente : elle est à recommencer.');
    }

    /**
     * Essaie un serveur : l'appelle, lit ses outils, et retient s'il est connecté. Un serveur ouvert à
     * tous se connecte ainsi, sans clé.
     *
     * @throws AddedServerRefused quand ce compte n'a pas ce serveur
     */
    public function test(string $account, string $id): ServerCheck
    {
        return $this->tried($this->own($account, $id)[0]);
    }

    /**
     * Retire un serveur : son adresse, sa clé et ses jetons s'effacent, avec ce que la personne a
     * choisi pour ses outils.
     *
     * @return bool faux quand ce compte n'a pas ce serveur
     */
    public function remove(string $account, string $id): bool
    {
        $server = $this->servers->find($account, $id);

        if (null === $server || !$this->servers->remove($account, $id)) {
            return false;
        }

        foreach (array_keys($this->choices->of($account)) as $tool) {
            if (str_starts_with((string) $tool, $server->prefix())) {
                $this->choices->forget($account, (string) $tool);
            }
        }

        return true;
    }

    /**
     * Retire tous les serveurs d'un compte, quand il disparaît.
     */
    public function removeAll(string $account): void
    {
        foreach ($this->servers->of($account) as $server) {
            $this->remove($account, $server->id);
        }
    }

    private function tried(AddedServer $server): ServerCheck
    {
        $secrets = $this->keys->secrets($server);
        $headers = $this->keys->headersOf($server);

        if (null === $secrets || null === $headers) {
            $now = $this->servers->find($server->account, $server->id);

            return $this->failed($server, null === $secrets || AddedServerState::Expired === $now?->state ? AddedServerRefused::DENIED : AddedServerRefused::UNREACHABLE);
        }

        $remote = $this->keys->remote($server, $secrets['url']);

        try {
            $tools = $this->listed($remote, $headers, $server);
        } catch (McpClientFailure $failure) {
            return $this->failed($server, \in_array($failure->kind, [McpClientFailure::DENIED, McpClientFailure::FORBIDDEN], true) ? AddedServerRefused::DENIED : AddedServerRefused::UNREACHABLE);
        } finally {
            $this->client->forget($remote->key($server->account));
        }

        $at = \DateTimeImmutable::createFromInterface($this->clock->now());
        $connected = $this->keys->change($server, static fn (AddedServer $now): AddedServer => $now->with(AddedServerState::Connected, $now->sealed, $at)) ?? throw self::unknown();

        return new ServerCheck(ServerConnection::of($connected), $tools);
    }

    /**
     * @param array<string, string> $headers
     *
     * @return list<string>
     *
     * @throws McpClientFailure
     */
    private function listed(RemoteServer $remote, #[\SensitiveParameter] array $headers, AddedServer $server): array
    {
        try {
            $tools = $this->client->listTools($remote, $headers, $remote->key($server->account));
        } catch (McpClientFailure $failure) {
            $other = McpClientFailure::DENIED === $failure->kind && [] !== $headers ? $this->keys->headersOf($server, $headers) : null;

            if (null === $other) {
                throw $failure;
            }

            $tools = $this->client->listTools($remote, $other, $remote->key($server->account));
        }

        return array_map(static fn (Tool $tool): string => RemoteTool::labelOf($tool), array_values(RemoteMcpToolbox::toolsFrom($remote, $tools)));
    }

    /**
     * Une connexion refusée est à refaire ; un serveur en panne garde la sienne.
     */
    private function failed(AddedServer $server, string $reason): ServerCheck
    {
        $server = $this->keys->change($server, static fn (AddedServer $now): ?AddedServer => AddedServerRefused::DENIED === $reason && AddedServerState::Connected === $now->state ? $now->with(AddedServerState::Expired, $now->sealed, $now->connectedAt) : null) ?? $server;

        return new ServerCheck(ServerConnection::of($server), [], AddedServerRefused::DENIED === $reason
            ? 'Ce service demande une connexion, ou ne reconnaît pas celle-ci.'
            : 'Ce service ne répond pas comme un serveur MCP. L\'adresse est peut-être à vérifier.', $reason);
    }

    /**
     * @return array{AddedServer, array{of: string, url: string}}
     *
     * @throws AddedServerRefused
     */
    private function own(string $account, string $id): array
    {
        $server = $this->servers->find($account, $id) ?? throw self::unknown();

        return [$server, $this->keys->secrets($server) ?? throw new AddedServerRefused(AddedServerRefused::UNKNOWN, 'Ce service ne s\'ouvre plus : il est à retirer, puis à ajouter de nouveau.')];
    }

    /**
     * Le serveur avec ce qui l'ouvre désormais, à essayer.
     *
     * @param array{url: string, key?: array{name: string, value: string}, oauth?: Oauth} $secrets
     *
     * @throws AddedServerRefused
     */
    private function saved(AddedServer $server, #[\SensitiveParameter] array $secrets): AddedServer
    {
        return $this->keys->change($server, fn (AddedServer $now): AddedServer => $now->with(AddedServerState::Waiting, $this->keys->sealed($now->account, $now->id, $secrets), $now->connectedAt)) ?? throw self::unknown();
    }

    private static function unknown(): AddedServerRefused
    {
        return new AddedServerRefused(AddedServerRefused::UNKNOWN, 'Ce service n\'est pas dans la liste.');
    }

    /**
     * @param list<string> $taken
     */
    private static function slug(string $title, array $taken): string
    {
        $base = substr((string) preg_replace('/[^a-z0-9]+/', '', strtr(mb_strtolower($title), self::PLAIN)), 0, 16);
        $base = '' === $base ? 'service' : $base;
        $slug = $base;

        for ($next = 2; \in_array($slug, $taken, true); ++$next) {
            $slug = $base.$next;
        }

        return $slug;
    }
}
