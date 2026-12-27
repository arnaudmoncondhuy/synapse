<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Mcp;

use ArnaudMoncondhuy\Synapse\Agent\Authorship;
use ArnaudMoncondhuy\Synapse\Agent\ContextArguments;
use ArnaudMoncondhuy\Synapse\Agent\EndsAnswer;
use ArnaudMoncondhuy\Synapse\Agent\Gesture;
use ArnaudMoncondhuy\Synapse\Agent\RemoteTool;
use ArnaudMoncondhuy\Synapse\Agent\WebBrowser;
use ArnaudMoncondhuy\Synapse\Features;
use ArnaudMoncondhuy\Synapse\Gateway\GestureQuota;
use ArnaudMoncondhuy\Synapse\McpCallAccount;
use ArnaudMoncondhuy\Synapse\McpCalls;
use ArnaudMoncondhuy\Synapse\SettingsStore;
use ArnaudMoncondhuy\Synapse\ToolAccess;
use ArnaudMoncondhuy\Synapse\ToolPlaces;
use Mcp\Capability\Registry\Loader\ExplicitElementLoader;
use Mcp\Capability\Registry\Loader\LoaderInterface;
use Mcp\Capability\RegistryInterface;
use Mcp\Schema\Tool as ExposedTool;
use Mcp\Schema\ToolAnnotations;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Platform\Tool\Tool;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * Les outils de l'assistant, servis aussi au serveur MCP de l'application : une seule définition
 * pour les deux portes, et les mêmes droits.
 *
 * Seuls les outils placés à l'endroit « mcp », quand l'application place ses outils, et que la
 * personne de la requête peut utiliser sont servis, et son droit se vérifie
 * encore à chaque appel. Un outil qui clôt une
 * réponse n'a pas de sens hors d'une réponse, et n'est pas servi. Un geste est annoncé comme tel,
 * pour que l'application cliente demande l'accord de la personne avant de l'appeler. Un outil
 * d'un serveur MCP distant n'est jamais redonné : il reste à l'assistant de l'application. Celui qui
 * fait lire une page web non plus : il n'ouvre que les adresses d'une conversation d'ici.
 */
final readonly class ToolboxMcpLoader implements LoaderInterface
{
    public function __construct(
        private ToolboxInterface $tools,
        private ToolAccess $access,
        private ToolPlaces $places = new ToolPlaces(),
        private ?McpCalls $calls = null,
        private ClockInterface $clock = new NativeClock(),
        private ?TokenStorageInterface $tokens = null,
        private ?LoggerInterface $logger = null,
        private ?SettingsStore $settings = null,
        private ?Features $features = null,
        private ?McpCallAccount $callAccount = null,
        private ?Authorship $authorship = null,
        private ?AgentWatch $watch = null,
        private ?GestureQuota $quota = null,
    ) {
    }

    public function load(RegistryInterface $registry): void
    {
        $entries = [];

        foreach ($this->tools->getTools() as $tool) {
            $class = $tool->getReference()->getClass();

            if (RemoteTool::class === $class || WebBrowser::TOOL === $tool->getName() || is_subclass_of($class, EndsAnswer::class) || !$this->places->offers($tool->getName(), ToolPlaces::MCP) || !$this->access->allows($tool->getName(), $class) || false === $this->features?->toolOn($tool->getName())) {
                continue;
            }

            $entries[] = [
                'definition' => new ExposedTool(
                    $tool->getName(),
                    null,
                    ContextArguments::hidden($tool)->getParameters() ?? ['type' => 'object', 'properties' => []],
                    $tool->getDescription(),
                    self::annotations($tool, is_subclass_of($class, Gesture::class)),
                ),
                'handler' => new McpToolHandler($this->tools, $this->access, $tool->getName(), $class, $this->calls, $this->clock, $this->tokens, $this->logger, $tool->getReference(), $this->settings, $this->features, $this->callAccount, $this->authorship, $this->watch, $this->quota),
            ];
        }

        new ExplicitElementLoader($entries)->load($registry);
    }

    private static function annotations(Tool $tool, bool $gesture): ToolAnnotations
    {
        return new ToolAnnotations(
            readOnlyHint: !$gesture && $tool->isReadOnly(),
            destructiveHint: $gesture || $tool->isDestructive(),
            idempotentHint: $tool->isIdempotent(),
            openWorldHint: $tool->isOpenWorld(),
        );
    }
}
