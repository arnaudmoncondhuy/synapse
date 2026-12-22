<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Mcp\Client;

use ArnaudMoncondhuy\Synapse\AddedServer;
use ArnaudMoncondhuy\Synapse\AddedServerRefused;
use ArnaudMoncondhuy\Synapse\AddedServers;
use ArnaudMoncondhuy\Synapse\AddedServerState;
use ArnaudMoncondhuy\Synapse\SecretSeal;
use Psr\Clock\ClockInterface;

/**
 * Ce qui ouvre les serveurs que les personnes ajoutent : leur adresse entière, leur clé, leurs
 * jetons, gardés scellés et ouverts le temps d'un échange. Un jeton près de finir se renouvelle
 * avant l'appel, une seule fois même quand plusieurs réponses le demandent ensemble ; un serveur qui
 * ne reconnaît plus la connexion passe à « à reconnecter ».
 *
 * Un scellé dit à quel compte et à quel serveur il est : déplacé sur une autre ligne de la base, il
 * n'ouvre rien.
 *
 * @phpstan-type Client array{id: string, secret: ?string, method: string}
 * @phpstan-type Oauth array{client: Client, endpoint: string, resource: string, access: string, refresh: ?string, until: ?int}
 * @phpstan-type Pending array{state: string, verifier: string, callback: string, until: int, client: Client, endpoint: string, resource: string, issuer: string, signs: bool}
 * @phpstan-type Secrets array{of: string, url: string, key?: array{name: string, value: string}, oauth?: Oauth, pending?: Pending}
 *
 * @internal
 */
final readonly class AddedServerKeys implements RemoteServers
{
    /** Combien de secondes avant son terme un jeton se renouvelle. */
    private const int AHEAD = 60;

    /**
     * @param int  $listFor  combien de secondes la liste d'outils d'un serveur se garde
     * @param bool $contacts si le modèle reçoit les courriels et les téléphones de leurs réponses
     */
    public function __construct(
        private AddedServers $servers,
        private SecretSeal $seal,
        private OauthClient $oauth,
        private ClockInterface $clock,
        private float $timeout = 10.0,
        private int $listFor = 300,
        private bool $contacts = false,
    ) {
    }

    public function of(?string $account): array
    {
        if (null === $account || '' === $account) {
            return [];
        }

        $remote = [];

        foreach ($this->servers->of($account) as $server) {
            $secrets = AddedServerState::Connected === $server->state ? $this->secrets($server) : null;

            if (null !== $secrets) {
                $remote[] = $this->remote($server, $secrets['url']);
            }
        }

        return $remote;
    }

    public function headers(RemoteServer $server, ?string $account): ?array
    {
        $added = $this->added($server, $account);

        return null === $added ? null : $this->headersOf($added);
    }

    public function renewed(RemoteServer $server, ?string $account, #[\SensitiveParameter] array $refused): ?array
    {
        $added = $this->added($server, $account);

        return null === $added ? null : $this->headersOf($added, $refused);
    }

    public function remote(AddedServer $server, string $url): RemoteServer
    {
        return new RemoteServer($server->name(), $url, $server->title, $server->prefix(), $this->contacts, $this->timeout, $this->listFor, $server->id.'|'.($server->connectedAt?->getTimestamp() ?? 0));
    }

    /**
     * Les en-têtes qui ouvrent ce serveur ; nuls quand plus rien ne l'ouvre.
     *
     * @param array<string, string>|null $refused ceux que le serveur vient de refuser
     *
     * @return array<string, string>|null
     */
    public function headersOf(AddedServer $server, #[\SensitiveParameter] ?array $refused = null): ?array
    {
        $secrets = $this->secrets($server);

        if (null === $secrets) {
            return null;
        }

        if (isset($secrets['oauth'])) {
            $headers = self::bearer($secrets['oauth']['access']);

            return $headers === $refused || $this->ends($secrets['oauth']) ? $this->renew($server, $refused) : $headers;
        }

        $headers = self::keyOf($secrets);

        if ($headers !== $refused) {
            return $headers;
        }

        $this->change($server, static fn (AddedServer $now, array $kept): ?AddedServer => self::keyOf($kept) === $refused ? $now->with(AddedServerState::Expired, $now->sealed, $now->connectedAt) : null);

        return null;
    }

    /**
     * Change un serveur tel que la base le garde maintenant, en étant seul à le faire.
     *
     * @param \Closure(AddedServer, Secrets): ?AddedServer $change nul pour le laisser comme il est
     *
     * @return AddedServer|null le serveur après ce travail ; nul quand il n'est plus là, ou ne s'ouvre plus
     */
    public function change(AddedServer $server, \Closure $change): ?AddedServer
    {
        return $this->servers->locked($server->account, $server->id, function () use ($server, $change): ?AddedServer {
            $now = $this->servers->find($server->account, $server->id);
            $secrets = null === $now ? null : $this->secrets($now);

            if (null === $now || null === $secrets) {
                return null;
            }

            $changed = $change($now, $secrets);

            if (null !== $changed) {
                $this->servers->update($changed);
            }

            return $changed ?? $now;
        });
    }

    /**
     * @return Secrets|null ce que le scellé garde ; nul quand il ne s'ouvre pas, ou n'est pas à ce serveur
     */
    public function secrets(AddedServer $server): ?array
    {
        $opened = $this->seal->open($server->sealed);
        $secrets = null === $opened ? null : json_decode($opened, true);

        if (!\is_array($secrets) || ($secrets['of'] ?? null) !== self::ownerOf($server->account, $server->id) || !\is_string($secrets['url'] ?? null)) {
            return null;
        }

        /* @var Secrets */
        return $secrets;
    }

    /**
     * @param array{url: string, key?: array{name: string, value: string}, oauth?: Oauth, pending?: Pending} $secrets
     */
    public function sealed(string $account, string $id, #[\SensitiveParameter] array $secrets): string
    {
        return $this->seal->seal(json_encode(['of' => self::ownerOf($account, $id)] + $secrets, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE));
    }

    /**
     * @param Client                                                 $client
     * @param array{access: string, refresh: ?string, seconds: ?int} $token
     *
     * @return Oauth
     */
    public function oauthOf(#[\SensitiveParameter] array $client, string $endpoint, string $resource, #[\SensitiveParameter] array $token, #[\SensitiveParameter] ?string $refresh = null): array
    {
        return [
            'client' => $client,
            'endpoint' => $endpoint,
            'resource' => $resource,
            'access' => $token['access'],
            'refresh' => $token['refresh'] ?? $refresh,
            'until' => null === $token['seconds'] ? null : $this->clock->now()->getTimestamp() + $token['seconds'],
        ];
    }

    /**
     * @param array<string, string>|null $refused
     *
     * @return array<string, string>|null
     */
    private function renew(AddedServer $server, #[\SensitiveParameter] ?array $refused): ?array
    {
        $headers = null;

        $this->change($server, function (AddedServer $now, array $secrets) use ($refused, &$headers): ?AddedServer {
            $oauth = $secrets['oauth'] ?? null;

            if (null === $oauth) {
                return null;
            }

            $headers = self::bearer($oauth['access']);

            if ($headers !== $refused && !$this->ends($oauth)) {
                return null;
            }

            $headers = null;
            $expired = $now->with(AddedServerState::Expired, $now->sealed, $now->connectedAt);

            if (null === $oauth['refresh']) {
                return $expired;
            }

            try {
                $token = $this->oauth->token($secrets['url'], $oauth['endpoint'], ['grant_type' => 'refresh_token', 'refresh_token' => $oauth['refresh']], $oauth['client'], $oauth['resource']);
            } catch (AddedServerRefused $failure) {
                return AddedServerRefused::DENIED === $failure->reason ? $expired : null;
            }

            $secrets['oauth'] = $this->oauthOf($oauth['client'], $oauth['endpoint'], $oauth['resource'], $token, $oauth['refresh']);
            $headers = self::bearer($token['access']);

            return $now->with($now->state, $this->sealed($now->account, $now->id, $secrets), $now->connectedAt);
        });

        return $headers;
    }

    /**
     * Le serveur tel que la base le garde maintenant, s'il est toujours celui de cette liste.
     */
    private function added(RemoteServer $server, ?string $account): ?AddedServer
    {
        $id = explode('|', $server->connection ?? '')[0];
        $added = null === $account || '' === $id ? null : $this->servers->find($account, $id);

        return AddedServerState::Connected === $added?->state ? $added : null;
    }

    /**
     * @param Oauth $oauth
     */
    private function ends(#[\SensitiveParameter] array $oauth): bool
    {
        return null !== $oauth['until'] && $oauth['until'] - self::AHEAD <= $this->clock->now()->getTimestamp();
    }

    /**
     * @param array{key?: array{name: string, value: string}} $secrets
     *
     * @return array<string, string>
     */
    private static function keyOf(#[\SensitiveParameter] array $secrets): array
    {
        return isset($secrets['key']) ? [$secrets['key']['name'] => $secrets['key']['value']] : [];
    }

    /**
     * @return array<string, string>
     */
    private static function bearer(#[\SensitiveParameter] string $token): array
    {
        return ['Authorization' => 'Bearer '.$token];
    }

    private static function ownerOf(string $account, string $id): string
    {
        return $id.'|'.$account;
    }
}
