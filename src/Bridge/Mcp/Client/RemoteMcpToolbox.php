<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Mcp\Client;

use ArnaudMoncondhuy\Synapse\Agent\OutsideText;
use ArnaudMoncondhuy\Synapse\Agent\RemoteTool;
use ArnaudMoncondhuy\Synapse\Agent\RunScope;
use ArnaudMoncondhuy\Synapse\McpCall;
use ArnaudMoncondhuy\Synapse\McpCalls;
use ArnaudMoncondhuy\Synapse\McpServerCredentials;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Agent\Toolbox\ToolResult;
use Symfony\AI\Platform\Contract\JsonSchema\Factory;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Tool\ExecutionReference;
use Symfony\AI\Platform\Tool\Tool;
use Symfony\AI\Platform\Tool\ToolEffectHints;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * Les outils de l'application, avec ceux des serveurs MCP distants qu'elle déclare.
 *
 * Un outil distant garde le schéma que son serveur lui donne, et son nom derrière le préfixe de
 * son serveur. Sa liste se garde le temps que le serveur déclare, pour chaque compte, car un
 * serveur peut montrer à chacun des outils différents. Un serveur qui ne répond pas n'a pas
 * d'outils, le temps de réessayer, et le journal de l'application le dit : la réponse continue
 * sans lui. Ce qu'un outil distant rend est un texte venu du dehors ; un appel qui n'aboutit pas
 * se dit au modèle en une phrase, sans le détail de la panne. Chaque appel s'inscrit au relevé
 * des appels MCP, avec son serveur.
 *
 * @phpstan-import-type JsonSchema from Factory
 *
 * @internal
 */
final class RemoteMcpToolbox implements ToolboxInterface
{
    /** Combien de secondes un serveur qui n'a pas répondu reste sans outils avant d'être relu. */
    public const int RETRY_AFTER = 30;

    /** Combien de secondes les serveurs d'une personne font attendre une réponse, tous ensemble, avant que les suivants soient laissés. */
    private const float PATIENCE = 30.0;

    public const string UNREACHABLE = 'Pas fait : le service « %s » ne répond pas, l\'outil « %s » n\'a pas servi. Dis-le à la personne, sans prétendre que c\'est fait.';

    public const string CLOSED = 'Pas fait : le service « %s » n\'est pas ouvert pour cette personne.';

    public const string ANSWERED = 'Ce que le service « %s » a répondu à « %s » :';

    public const string ANSWERED_ERROR = 'Le service « %s » a répondu par une erreur à « %s » : rien n\'y a été fait.';

    /** @var array<string, array{until: int, tools: array<string, array{tool: Tool, server: RemoteServer, name: string}>}> */
    private array $lists = [];

    /** @var array<string, true> les outils distants écartés, déjà dits au journal */
    private array $told = [];

    /**
     * @param list<RemoteServer>|RemoteServers $servers ceux que l'application déclare, ou ceux qui dépendent de la personne
     */
    public function __construct(
        private readonly ToolboxInterface $inner,
        private readonly McpHttpClient $client,
        private readonly array|RemoteServers $servers,
        private readonly ?McpServerCredentials $credentials = null,
        private readonly ?RunScope $scope = null,
        private readonly ?McpCalls $calls = null,
        private readonly ClockInterface $clock = new NativeClock(),
        private readonly ?LoggerInterface $logger = null,
        private readonly ?CacheInterface $cache = null,
        private readonly float $patience = self::PATIENCE,
    ) {
    }

    public function getTools(): array
    {
        $tools = $this->inner->getTools();
        $taken = array_flip(array_map(static fn (Tool $tool): string => $tool->getName(), $tools));

        foreach ($this->offered($this->account()) as $remotes) {
            foreach ($remotes as $name => $remote) {
                if (!isset($taken[$name])) {
                    $tools[] = $remote['tool'];
                    $taken[$name] = true;
                } elseif (!isset($this->told[$name])) {
                    $this->told[$name] = true;
                    $this->logger?->warning('L\'outil « {tool} » du serveur MCP « {server} » est écarté : un autre outil porte déjà ce nom.', ['tool' => $name, 'server' => $remote['server']->name]);
                }
            }
        }

        return $tools;
    }

    public function execute(ToolCall $toolCall): ToolResult
    {
        foreach ($this->inner->getTools() as $tool) {
            if ($tool->getName() === $toolCall->getName()) {
                return $this->inner->execute($toolCall);
            }
        }

        $account = $this->account();

        foreach ($this->offered($account) as $remotes) {
            $remote = $remotes[$toolCall->getName()] ?? null;

            if (null !== $remote) {
                return new ToolResult($toolCall, $this->call($remote['server'], $remote['name'], $toolCall->getArguments(), $account));
            }
        }

        return $this->inner->execute($toolCall);
    }

    /**
     * L'outil que ce serveur donne sous ce nom à ce compte ; nul quand il ne le donne pas.
     */
    public function toolOf(string $server, string $tool, ?string $account): ?Tool
    {
        foreach ($this->toolsOf($this->named($server, $account), $account) as $remote) {
            if ($remote['name'] === $tool) {
                return $remote['tool'];
            }
        }

        return null;
    }

    /**
     * Le résultat entier de l'outil de ce serveur ; nul quand le serveur n'est pas ouvert à ce compte.
     *
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>|null
     *
     * @throws McpClientFailure
     */
    public function resultOf(string $server, string $tool, array $arguments, ?string $account): ?array
    {
        return $this->exchange($this->named($server, $account), $tool, $arguments, $account);
    }

    private function named(string $name, ?string $account): RemoteServer
    {
        foreach ($this->serversOf($account) as $server) {
            if ($server->name === $name) {
                return $server;
            }
        }

        throw new \InvalidArgumentException(\sprintf('Aucun serveur MCP ne se nomme « %s ».', $name));
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function call(RemoteServer $server, string $tool, array $arguments, ?string $account): OutsideText|string
    {
        try {
            $result = $this->exchange($server, $tool, $arguments, $account);
        } catch (McpClientFailure) {
            return \sprintf(self::UNREACHABLE, $server->title, $tool);
        }

        if (null === $result) {
            return \sprintf(self::CLOSED, $server->title);
        }

        return new OutsideText(self::textOf($result), \sprintf(true === ($result['isError'] ?? false) ? self::ANSWERED_ERROR : self::ANSWERED, $server->title, $tool), $server->contacts);
    }

    /**
     * Un appel d'outil, inscrit au relevé quelle que soit son issue ; nul quand le serveur n'est pas
     * ouvert à ce compte.
     *
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>|null
     *
     * @throws McpClientFailure
     */
    private function exchange(RemoteServer $server, string $tool, array $arguments, ?string $account): ?array
    {
        $start = hrtime(true);
        $outcome = McpCall::FAILED;

        try {
            $headers = $this->headersFor($server, $account);

            if (null === $headers) {
                $outcome = McpCall::REFUSED;

                return null;
            }

            $result = $this->opening($server, $account, $headers, fn (#[\SensitiveParameter] array $headers): array => $this->client->callTool($server, $headers, $server->key($account), $tool, $arguments));
            $outcome = true === ($result['isError'] ?? false) ? McpCall::FAILED : McpCall::DONE;

            return $result;
        } catch (McpClientFailure $failure) {
            $this->client->forget($server->key($account));
            $this->logger?->warning('L\'outil « {tool} » du serveur MCP « {server} » n\'a pas servi : {reason}', ['tool' => $tool, 'server' => $server->name] + self::told($server, $failure));

            throw $failure;
        } finally {
            $this->record($server, $tool, $arguments, $account, intdiv(hrtime(true) - $start, 1_000_000), $outcome);
        }
    }

    /**
     * Les outils de chaque serveur de ce compte. Passé le temps que leurs listes peuvent prendre
     * ensemble, un serveur dont la liste n'est pas déjà lue reste sans outils, le temps de réessayer.
     *
     * @return iterable<array<string, array{tool: Tool, server: RemoteServer, name: string}>>
     */
    private function offered(?string $account): iterable
    {
        $spent = 0.0;

        foreach ($this->serversOf($account) as $server) {
            $key = $server->key($account);
            $now = $this->clock->now()->getTimestamp();

            if ($spent >= $this->patience && ($this->lists[$key]['until'] ?? 0) <= $now) {
                $this->lists[$key] = ['until' => $now + self::RETRY_AFTER, 'tools' => []];
                $this->logger?->warning('Les serveurs MCP répondent trop lentement : les outils de « {server} » manquent à l\'assistant pendant {seconds} secondes.', ['server' => $server->name, 'seconds' => self::RETRY_AFTER]);
            }

            $start = microtime(true);
            $tools = $this->toolsOf($server, $account);
            $spent += microtime(true) - $start;

            yield $tools;
        }
    }

    /**
     * Les outils de ce serveur pour ce compte, par le nom que le modèle voit.
     *
     * @return array<string, array{tool: Tool, server: RemoteServer, name: string}>
     */
    private function toolsOf(RemoteServer $server, ?string $account): array
    {
        $key = $server->key($account);
        $now = $this->clock->now()->getTimestamp();

        if (isset($this->lists[$key]) && $this->lists[$key]['until'] > $now) {
            return $this->lists[$key]['tools'];
        }

        $headers = $this->headersFor($server, $account);

        if (null === $headers) {
            return [];
        }

        $fetch = function () use ($server, $account, $headers, $key): array {
            try {
                $tools = $this->opening($server, $account, $headers, fn (#[\SensitiveParameter] array $headers): array => $this->client->listTools($server, $headers, $key));

                return ['ok' => true, 'tools' => $server->added() ? AddedToolText::kept($tools) : $tools];
            } catch (McpClientFailure $failure) {
                $this->client->forget($key);
                $this->logger?->warning('Le serveur MCP « {server} » n\'a pas donné ses outils : ils manquent à l\'assistant pendant {seconds} secondes. {reason}', ['server' => $server->name, 'seconds' => self::RETRY_AFTER] + self::told($server, $failure));

                return ['ok' => false, 'tools' => []];
            }
        };

        $listed = $this->listed($fetch, $server, $account);
        $ok = \is_array($listed) && true === ($listed['ok'] ?? null);
        $tools = [];

        foreach (self::toolsFrom($server, $ok && \is_array($listed['tools'] ?? null) ? $listed['tools'] : []) as $name => $built) {
            $tools[$name] = ['tool' => $built, 'server' => $server, 'name' => (string) $built->getMetadataValue(RemoteTool::NAME)];
        }

        $this->lists[$key] = ['until' => $now + ($ok ? $server->listFor : self::RETRY_AFTER), 'tools' => $tools];

        return $tools;
    }

    /**
     * Les outils décrits par ce serveur, par le nom que le modèle voit.
     *
     * @param array<mixed> $described
     *
     * @return array<string, Tool>
     */
    public static function toolsFrom(RemoteServer $server, array $described): array
    {
        $tools = [];

        foreach ($server->added() ? AddedToolText::kept($described) : $described as $one) {
            $built = \is_array($one) ? self::build($server, $one) : null;

            if (null !== $built && !isset($tools[$built->getName()])) {
                $tools[$built->getName()] = $built;
            }
        }

        return $tools;
    }

    /**
     * L'échange avec ces en-têtes, puis une seule fois avec d'autres quand le serveur refuse ceux-ci
     * et qu'il y en a.
     *
     * @template T
     *
     * @param array<string, string>              $headers
     * @param \Closure(array<string, string>): T $exchange
     *
     * @return T
     */
    private function opening(RemoteServer $server, ?string $account, #[\SensitiveParameter] array $headers, \Closure $exchange): mixed
    {
        try {
            return $exchange($headers);
        } catch (McpClientFailure $failure) {
            try {
                $other = $this->servers instanceof RemoteServers && McpClientFailure::DENIED === $failure->kind ? $this->servers->renewed($server, $account, $headers) : null;
            } catch (\Throwable $broken) {
                $this->logger?->error('La connexion au serveur MCP « {server} » n\'a pas pu se renouveler.', ['server' => $server->name, 'exception' => $broken]);
                $other = null;
            }

            if (null === $other) {
                throw $failure;
            }

            return $exchange($other);
        }
    }

    /**
     * @return list<RemoteServer>
     */
    private function serversOf(?string $account): array
    {
        if (\is_array($this->servers)) {
            return $this->servers;
        }

        try {
            return $this->servers->of($account);
        } catch (\Throwable $failure) {
            $this->logger?->error('Les serveurs MCP ajoutés par les personnes n\'ont pas pu être lus : leurs outils manquent à l\'assistant.', ['exception' => $failure]);

            return [];
        }
    }

    /**
     * Ce que le journal dit d'une panne. L'adresse d'un serveur ajouté et ce qu'il répond n'y vont
     * pas : l'une peut porter une clé, l'autre est à la personne.
     *
     * @return array<string, mixed>
     */
    private static function told(RemoteServer $server, McpClientFailure $failure): array
    {
        return $server->added() ? ['reason' => $failure->kind] : ['reason' => $failure->getMessage(), 'exception' => $failure];
    }

    /**
     * La liste lue du serveur, ou celle que le cache de l'application garde : ce qu'il rend ne se
     * suppose pas bien formé. Une connexion refaite relit la liste, et la range à la place de
     * l'ancienne.
     *
     * @param \Closure(): array{ok: bool, tools: list<array<mixed>>} $fetch
     */
    private function listed(\Closure $fetch, RemoteServer $server, ?string $account): mixed
    {
        if (null === $this->cache) {
            return $fetch();
        }

        $key = 'synapse_mcp_tools_'.hash('sha256', $server->url.'|'.$server->name.'|'.($account ?? ''));
        $read = static function (ItemInterface $item) use ($fetch, $server): array {
            $listed = $fetch();
            $item->expiresAfter($listed['ok'] ? $server->listFor : self::RETRY_AFTER);

            return $listed + ['connection' => $server->connection];
        };
        $connection = static fn (mixed $listed): mixed => \is_array($listed) ? ($listed['connection'] ?? null) : null;
        $listed = $this->cache->get($key, $read);

        if ($connection($listed) !== $server->connection) {
            $this->cache->delete($key);
            $listed = $this->cache->get($key, $read);
        }

        return $listed;
    }

    /**
     * @return array<string, string>|null
     */
    private function headersFor(RemoteServer $server, ?string $account): ?array
    {
        try {
            return match (true) {
                $this->servers instanceof RemoteServers => $this->servers->headers($server, $account),
                null === $this->credentials => [],
                default => $this->credentials->headers($server->name, $account),
            };
        } catch (\Throwable $failure) {
            $this->logger?->warning('Les en-têtes du serveur MCP « {server} » n\'ont pas pu être donnés : ses outils manquent à l\'assistant.', ['server' => $server->name, 'exception' => $failure]);

            return null;
        }
    }

    /**
     * L'outil tel que le modèle le voit, d'après ce que le serveur en dit ; nul quand le serveur ne
     * lui donne pas de nom.
     *
     * @param array<mixed> $described
     */
    private static function build(RemoteServer $server, array $described): ?Tool
    {
        $remote = \is_string($described['name'] ?? null) ? $described['name'] : '';
        $name = substr($server->prefix.preg_replace('/[^A-Za-z0-9_-]/', '_', $remote), 0, 64);

        if ('' === $remote) {
            return null;
        }

        $annotations = \is_array($described['annotations'] ?? null) ? $described['annotations'] : [];
        $hint = static fn (string $key): ?bool => \is_bool($annotations[$key] ?? null) ? $annotations[$key] : null;
        $title = \is_string($described['title'] ?? null) ? $described['title'] : (\is_string($annotations['title'] ?? null) ? $annotations['title'] : null);
        $description = \is_string($described['description'] ?? null) ? trim($described['description']) : '';
        /** @var JsonSchema|null $schema */
        $schema = \is_array($described['inputSchema'] ?? null) ? self::withoutEmptyProperties($described['inputSchema']) : null;

        return new Tool(
            new ExecutionReference(RemoteTool::class, $server->name),
            $name,
            '['.$server->title.'] '.($server->added() ? AddedToolText::framed('' === $description ? $remote : $description) : ('' === $description ? $remote : $description)),
            $schema,
            [RemoteTool::SERVER => $server->name, RemoteTool::NAME => $remote, RemoteTool::TITLE => $title, RemoteTool::SERVER_TITLE => $server->title, RemoteTool::ADDED => $server->added()],
            new ToolEffectHints($hint('readOnlyHint'), $hint('destructiveHint'), $hint('idempotentHint'), $hint('openWorldHint')),
        );
    }

    /**
     * Le schéma tel que le serveur le donne, sans les listes de propriétés vides, qu'un objet JSON
     * vide décodé change en liste.
     *
     * @param array<mixed> $schema
     *
     * @return array<mixed>
     */
    private static function withoutEmptyProperties(array $schema): array
    {
        foreach ($schema as $key => $value) {
            if ('properties' === $key && [] === $value) {
                unset($schema[$key]);
            } elseif (\is_array($value)) {
                $schema[$key] = self::withoutEmptyProperties($value);
            }
        }

        return $schema;
    }

    /**
     * Le texte de ce que l'outil a rendu : ses parties de texte, ou son contenu structuré.
     *
     * @param array<string, mixed> $result
     */
    public static function textOf(array $result): string
    {
        $parts = [];

        foreach (\is_array($result['content'] ?? null) ? $result['content'] : [] as $content) {
            if (!\is_array($content)) {
                continue;
            }

            $parts[] = match ($content['type'] ?? null) {
                'text' => \is_string($content['text'] ?? null) ? $content['text'] : '',
                'resource' => \is_array($content['resource'] ?? null) && \is_string($content['resource']['text'] ?? null) ? $content['resource']['text'] : '(une ressource)',
                'resource_link' => \is_string($content['uri'] ?? null) ? $content['uri'] : '(un lien)',
                'image' => '(une image)',
                'audio' => '(un son)',
                default => '',
            };
        }

        $text = trim(implode("\n\n", array_filter($parts, static fn (string $part): bool => '' !== $part)));

        if ('' === $text && \is_array($result['structuredContent'] ?? null)) {
            $text = json_encode($result['structuredContent'], \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES) ?: '';
        }

        return '' === $text ? '(rien)' : $text;
    }

    private function account(): ?string
    {
        return $this->scope?->context()?->account;
    }

    /**
     * @param array<string, mixed>                           $arguments
     * @param McpCall::DONE|McpCall::REFUSED|McpCall::FAILED $outcome
     */
    private function record(RemoteServer $server, string $tool, array $arguments, ?string $account, int $durationMs, string $outcome): void
    {
        try {
            $this->calls?->add(new McpCall(Uuid::v7()->toRfc4122(), $this->clock->now(), $tool, $account, array_map(strval(...), array_keys($arguments)), $durationMs, $outcome, $server->name));
        } catch (\Throwable $unwritten) {
            $this->logger?->error('L\'appel de l\'outil « {tool} » au serveur MCP « {server} » n\'a pas pu s\'inscrire au relevé.', ['tool' => $tool, 'server' => $server->name, 'exception' => $unwritten]);
        }
    }
}
