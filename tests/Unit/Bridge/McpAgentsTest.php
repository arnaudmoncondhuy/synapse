<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit\Bridge;

use ArnaudMoncondhuy\Synapse\Agent\Authorship;
use ArnaudMoncondhuy\Synapse\Agent\RunScope;
use ArnaudMoncondhuy\Synapse\Bridge\Mcp\AgentWatch;
use ArnaudMoncondhuy\Synapse\Bridge\Mcp\TokenCallAgent;
use ArnaudMoncondhuy\Synapse\Bridge\Mcp\ToolboxMcpLoader;
use ArnaudMoncondhuy\Synapse\Bridge\Security\PermissionToolAccess;
use ArnaudMoncondhuy\Synapse\McpAgentAddress;
use ArnaudMoncondhuy\Synapse\McpAgentAlerts;
use ArnaudMoncondhuy\Synapse\McpCallAgent;
use ArnaudMoncondhuy\Synapse\SetBy;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryMcpAgents;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\Tool\SetDueTool;
use Mcp\Capability\Registry;
use Mcp\Capability\Registry\ReferenceHandler;
use Mcp\Server\Session\InMemorySessionStore;
use Mcp\Server\Session\Session;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Toolbox\Toolbox;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\InMemoryUser;

/**
 * Le suivi des agents qui appellent le serveur MCP, et ce qu'un appel MCP fixe.
 */
final class McpAgentsTest extends TestCase
{
    public function testAKnownAgentThatCallsFromANewAddressAlertsAndItsFirstCallDoesNot(): void
    {
        $clock = new MockClock('2026-12-21 10:00:00');
        $agents = new InMemoryMcpAgents();
        $requests = new RequestStack();
        $alerts = new class implements McpAgentAlerts {
            /** @var list<array{string, list<string>}> */
            public array $told = [];

            public function newAddress(McpAgentAddress $seen, array $known): void
            {
                $this->told[] = [$seen->address, array_map(static fn (McpAgentAddress $address): string => $address->address, $known)];
            }
        };
        $watch = new AgentWatch($agents, $requests, $clock, new FixedAgent('tablette'), $alerts, days: 90);
        $from = static function (string $address) use ($requests, $watch): void {
            $requests->push(Request::create('/mcp', 'POST', server: ['REMOTE_ADDR' => $address]));
            $watch->seen('anne');
            $requests->pop();
        };

        $from('203.0.113.7');
        $clock->modify('+1 hour');
        $from('203.0.113.7');
        $told = static fn (): array => $alerts->told;
        self::assertSame([], $told(), 'le premier passage d\'un agent est admis sans alerte');

        $clock->modify('+1 hour');
        $from('198.51.100.20');
        self::assertSame([['198.51.100.20', ['203.0.113.7']]], $told(), 'une adresse nouvelle pour un agent connu alerte');

        $latest = $agents->latest()[0];
        self::assertSame(['tablette', '198.51.100.20', 'anne', '2026-12-21 12:00'], [$latest->agent, $latest->address, $latest->account, $latest->lastSeenAt->format('Y-m-d H:i')], 'le dernier passage de l\'agent se lit');

        $clock->modify('+100 days');
        $from('192.0.2.1');
        self::assertSame([['198.51.100.20', ['203.0.113.7']]], $alerts->told, 'au-delà de la fenêtre, l\'agent repart comme neuf');
        self::assertCount(1, $agents->addresses('tablette', $clock->now()->modify('-1 year')), 'et ses vieilles adresses s\'oublient');
    }

    public function testAnMcpCallIsFollowedAndWhatItsToolWritesIsSetByAConnector(): void
    {
        $clock = new MockClock('2026-12-21 10:00:00');
        $agents = new InMemoryMcpAgents();
        $requests = new RequestStack();
        $requests->push(Request::create('/mcp', 'POST', server: ['REMOTE_ADDR' => '203.0.113.7']));
        $tokens = new TokenStorage();
        $token = new UsernamePasswordToken(new InMemoryUser('anne', null), 'mcp');
        $token->setAttribute(TokenCallAgent::CLIENT, 'client-claude');
        $tokens->setToken($token);
        $scope = new RunScope();
        $authorship = new Authorship($scope);
        $tool = new SetDueTool($authorship);
        $registry = new Registry();
        new ToolboxMcpLoader(new Toolbox([$tool]), new PermissionToolAccess(), clock: $clock, tokens: $tokens, authorship: $authorship, watch: new AgentWatch($agents, $requests, $clock, new TokenCallAgent($tokens)))->load($registry);

        new ReferenceHandler()->handle($registry->getTool('set_due'), ['due' => '2026-12-24', '_session' => new Session(new InMemorySessionStore())]);

        self::assertSame([SetBy::Connector], $tool->by, 'l\'outil sait qu\'un service relié écrit');
        self::assertSame(SetBy::Connector, $tool->origins->of('due'));
        self::assertSame(SetBy::Person, $authorship->current(), 'après l\'appel, plus rien n\'est déclaré');
        self::assertSame(['client-claude', 'anne'], [$agents->latest()[0]->agent, $agents->latest()[0]->account], 'l\'agent est le client OAuth du jeton, le compte celui de l\'appel');
        self::assertSame('anne', new TokenCallAgent(self::tokensOf(new UsernamePasswordToken(new InMemoryUser('anne', null), 'mcp')))->agent(), 'sans client OAuth, la personne du jeton');
    }

    private static function tokensOf(UsernamePasswordToken $token): TokenStorage
    {
        $tokens = new TokenStorage();
        $tokens->setToken($token);

        return $tokens;
    }
}

final readonly class FixedAgent implements McpCallAgent
{
    public function __construct(
        private string $name,
    ) {
    }

    public function agent(): string
    {
        return $this->name;
    }
}
