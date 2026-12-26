<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Mcp;

use ArnaudMoncondhuy\Synapse\ActingAccount;
use ArnaudMoncondhuy\Synapse\Agent\RemoteTool;
use ArnaudMoncondhuy\Synapse\Agent\RunScope;
use ArnaudMoncondhuy\Synapse\Bridge\Mcp\Client\McpClientFailure;
use ArnaudMoncondhuy\Synapse\Bridge\Mcp\Client\RemoteMcpToolbox;
use ArnaudMoncondhuy\Synapse\CallContext;
use ArnaudMoncondhuy\Synapse\Features;
use ArnaudMoncondhuy\Synapse\LendsRights;
use ArnaudMoncondhuy\Synapse\RemoteToolFailed;
use ArnaudMoncondhuy\Synapse\ToolAccess;
use ArnaudMoncondhuy\Synapse\ToolChoices;
use ArnaudMoncondhuy\Synapse\ToolConsent;
use Symfony\AI\Platform\Tool\Tool;

/**
 * Les outils des serveurs MCP que l'application déclare (`synapse.mcp_clients`), lus par son code
 * sans passer par un modèle.
 *
 * L'appel suit le chemin de ceux de l'assistant : les en-têtes de l'application, le délai du serveur,
 * le relevé des appels MCP, le droit du serveur, l'outil coupé dans les réglages. Personne n'est là
 * pour donner un accord : seul un outil que son serveur annonce en lecture seule est appelé, et pas
 * quand la personne l'a bloqué ou veut qu'on lui demande. Les limites d'actions (`ceilings.gestures`)
 * et les accords que l'application exige ({@see \ArnaudMoncondhuy\Synapse\Approvals}) ne valent que
 * pour l'assistant.
 */
final readonly class RemoteTools
{
    public function __construct(
        private RemoteMcpToolbox $toolbox,
        private ToolAccess $access,
        private RunScope $scope,
        private Features $features,
        private ToolChoices $choices,
        private ?ActingAccount $acting = null,
    ) {
    }

    /**
     * Ce que l'outil rend : son contenu structuré, sinon son texte, décodé quand c'est du JSON. C'est
     * un texte venu du dehors : s'il part ensuite au modèle, il se met dans un
     * {@see \ArnaudMoncondhuy\Synapse\Agent\OutsideText}.
     *
     * @param string               $server    le nom du serveur, tel que l'application le déclare
     * @param string               $tool      le nom que le serveur donne à l'outil, sans préfixe
     * @param array<string, mixed> $arguments
     * @param string|null          $account   le compte pour lequel lire ; nul, celui de la réponse en
     *                                        cours, sinon celui pour lequel l'application agit
     *
     * @return array<mixed>|string
     *
     * @throws RemoteToolFailed          quand le serveur n'a rien rendu
     * @throws \InvalidArgumentException quand aucun serveur déclaré ne porte ce nom
     */
    public function read(string $server, string $tool, array $arguments = [], ?string $account = null): array|string
    {
        $account ??= ($this->scope->context() ?? CallContext::none())->actingFor($this->acting)->account;
        $found = $this->toolbox->toolOf($server, $tool, $account)
            ?? throw new RemoteToolFailed(RemoteToolFailed::ABSENT, \sprintf('Le serveur MCP « %s » ne donne pas l\'outil « %s » : il ne répond pas, ne le connaît pas, ou n\'est pas ouvert à ce compte.', $server, $tool));

        if (null !== $why = $this->refusal($found, $account)) {
            throw new RemoteToolFailed(RemoteToolFailed::REFUSED, \sprintf('L\'outil « %s » du serveur MCP « %s » n\'est pas appelé : %s.', $tool, $server, $why));
        }

        try {
            $result = $this->toolbox->resultOf($server, $tool, $arguments, $account);
        } catch (McpClientFailure) {
            throw new RemoteToolFailed(RemoteToolFailed::UNREACHABLE, \sprintf('Le serveur MCP « %s » n\'a pas répondu à « %s ».', $server, $tool));
        }

        if (null === $result) {
            throw new RemoteToolFailed(RemoteToolFailed::ABSENT, \sprintf('Le serveur MCP « %s » n\'est pas ouvert à ce compte.', $server));
        }

        if (true === ($result['isError'] ?? false)) {
            throw new RemoteToolFailed(RemoteToolFailed::ERROR, \sprintf('Le serveur MCP « %s » a répondu par une erreur à « %s ».', $server, $tool));
        }

        if (\is_array($result['structuredContent'] ?? null)) {
            return $result['structuredContent'];
        }

        $text = RemoteMcpToolbox::textOf($result);
        $decoded = json_decode($text, true);

        return \is_array($decoded) ? $decoded : $text;
    }

    private function refusal(Tool $tool, ?string $account): ?string
    {
        $name = $tool->getName();
        $allowed = null === $account
            ? $this->access->allows($name, RemoteTool::class)
            : $this->access instanceof LendsRights && $this->access->allowsFor($account, $name, RemoteTool::class);

        return match (true) {
            !$allowed => 'le droit manque',
            !$tool->isReadOnly() => 'son serveur ne l\'annonce pas en lecture seule',
            !$this->features->toolOn($name) => 'il est coupé dans les réglages',
            null !== $account && \in_array($this->choices->of($account)[$name] ?? null, [ToolConsent::Forbidden, ToolConsent::Ask], true) => 'la personne ne le laisse pas servir sans son accord',
            default => null,
        };
    }
}
