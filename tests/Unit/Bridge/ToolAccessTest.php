<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit\Bridge;

use ArnaudMoncondhuy\Synapse\Bridge\Mcp\McpToolHandler;
use ArnaudMoncondhuy\Synapse\Bridge\Mcp\ToolboxMcpLoader;
use ArnaudMoncondhuy\Synapse\Bridge\Security\PermissionToolAccess;
use ArnaudMoncondhuy\Synapse\McpCall;
use ArnaudMoncondhuy\Synapse\McpCalls;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\Tool\BrokenTool;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\Tool\DeleteNoteTool;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\Tool\LookUpTool;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\Tool\SecretTool;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\Tool\TakeMessageTool;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\Tool\UndeclaredTool;
use ArnaudMoncondhuy\Synapse\Tool\AskPersonTool;
use ArnaudMoncondhuy\Synapse\ToolPlaces;
use Mcp\Server\Capability\Registry;
use Mcp\Server\Capability\Registry\ReferenceHandler;
use Mcp\Server\Exception\ToolCallException;
use Mcp\Server\Session\InMemorySessionStore;
use Mcp\Server\Session\Session;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Toolbox\Toolbox;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

final class ToolAccessTest extends TestCase
{
    public function testAToolWithoutPermissionIsOpenAndOneWithAPermissionNeedsIt(): void
    {
        $access = new PermissionToolAccess(self::granting(['ROLE_ACCOUNTING']));
        $refused = new PermissionToolAccess(self::granting([]));

        self::assertTrue($refused->allows('look_up', LookUpTool::class));
        self::assertTrue($access->allows('read_salaries', SecretTool::class));
        self::assertFalse($refused->allows('read_salaries', SecretTool::class));
    }

    public function testAPermissionThatCannotBeCheckedIsNotAssumed(): void
    {
        self::assertFalse(new PermissionToolAccess()->allows('read_salaries', SecretTool::class));
    }

    public function testAToolThatSaysNothingIsClosedAndOneOpenToAnyoneIsOpen(): void
    {
        $access = new PermissionToolAccess(self::granting(['ROLE_ADMIN']));

        self::assertFalse($access->allows('undeclared', UndeclaredTool::class), 'un oubli ne passe pas pour une ouverture');
        self::assertTrue($access->allows('look_up', LookUpTool::class));
    }

    public function testAPackageToolGetsItsPermissionFromTheConfiguration(): void
    {
        $access = new PermissionToolAccess(self::granting([]), ['generate_image' => 'ROLE_ARTIST']);

        self::assertFalse($access->allows('generate_image', AskPersonTool::class));
        self::assertTrue($access->allows('ask_person', AskPersonTool::class));
    }

    public function testTheMcpServerOffersTheSameToolsWithTheSameRights(): void
    {
        $instances = [new LookUpTool(), new DeleteNoteTool(), new TakeMessageTool(), new SecretTool()];
        $registry = new Registry();

        new ToolboxMcpLoader(new Toolbox($instances), new PermissionToolAccess(self::granting([])))->load($registry);

        $offered = [];
        foreach ($registry->getTools()->references as $name => $tool) {
            $offered[$name] = $tool->annotations?->destructiveHint;
        }
        ksort($offered);

        self::assertSame(['delete_note', 'look_up'], array_keys($offered), 'ni l\'outil interdit, ni celui qui clôt une réponse');
        self::assertTrue($offered['delete_note'], 'le geste est annoncé comme tel');
    }

    public function testWhenTheApplicationPlacesItsToolsTheMcpServerOffersOnlyThosePlacedThere(): void
    {
        $registry = new Registry();
        $places = new ToolPlaces(['look_up' => ['assistant'], 'delete_note' => ['assistant', ToolPlaces::MCP]]);

        new ToolboxMcpLoader(new Toolbox([new LookUpTool(), new DeleteNoteTool()]), new PermissionToolAccess(self::granting([])), $places)->load($registry);

        self::assertSame(['delete_note'], array_keys($registry->getTools()->references));
    }

    public function testEveryMcpCallIsRecordedWithTheNamesOfItsParametersButNeverTheirValues(): void
    {
        $granted = ['ROLE_ACCOUNTING'];
        $checker = new class($granted) implements AuthorizationCheckerInterface {
            /**
             * @param list<string> $granted
             */
            public function __construct(public array $granted)
            {
            }

            public function isGranted(mixed $attribute, mixed $subject = null, ?\Symfony\Component\Security\Core\Authorization\AccessDecision $accessDecision = null): bool
            {
                return \in_array($attribute, $this->granted, true);
            }
        };
        $calls = new class implements McpCalls {
            /** @var list<McpCall> */
            public array $kept = [];

            public function add(McpCall $call): void
            {
                $this->kept[] = $call;
            }

            public function latest(int $limit = 50): array
            {
                return array_reverse($this->kept);
            }
        };
        $registry = new Registry();
        new ToolboxMcpLoader(new Toolbox([new LookUpTool(), new SecretTool()]), new PermissionToolAccess($checker), calls: $calls)->load($registry);
        $handler = new ReferenceHandler();
        $session = ['_session' => new Session(new InMemorySessionStore())];

        $handler->handle($registry->getTool('look_up'), ['name' => 'Durand'] + $session);
        $checker->granted = [];
        try {
            $handler->handle($registry->getTool('read_salaries'), $session);
        } catch (\Throwable) {
        }

        self::assertCount(2, $calls->kept);
        self::assertSame(['look_up', McpCall::DONE, ['name']], [$calls->kept[0]->tool, $calls->kept[0]->outcome, $calls->kept[0]->parameters]);
        self::assertSame(['read_salaries', McpCall::REFUSED], [$calls->kept[1]->tool, $calls->kept[1]->outcome], 'un appel refusé s\'inscrit aussi');
        self::assertStringNotContainsString('Durand', serialize($calls->kept), 'aucune valeur envoyée ne se garde');
    }

    public function testAToolThatFailsThroughMcpExplainsItInFrenchWithoutItsTechnicalMessage(): void
    {
        $registry = new Registry();
        new ToolboxMcpLoader(new Toolbox([new BrokenTool()]), new PermissionToolAccess())->load($registry);
        $handler = new ReferenceHandler();
        $session = ['_session' => new Session(new InMemorySessionStore())];

        $told = [];
        foreach (['panne', 'Zoé'] as $name) {
            try {
                $handler->handle($registry->getTool('broken'), ['name' => $name] + $session);
            } catch (\Throwable $failure) {
                self::assertInstanceOf(ToolCallException::class, $failure);
                $told[] = $failure->getMessage();
            }
        }

        self::assertCount(2, $told);
        self::assertStringContainsString('panne interne', $told[0]);
        self::assertStringNotContainsString('SQLSTATE', $told[0]);
        self::assertSame('Rien n\'a été fait : aucune fiche ne s\'appelle « Zoé ».', $told[1]);
    }

    public function testAnMcpCallChecksTheRightAgainWhenItIsMade(): void
    {
        $granted = ['ROLE_ACCOUNTING'];
        $checker = new class($granted) implements AuthorizationCheckerInterface {
            /**
             * @param list<string> $granted
             */
            public function __construct(public array $granted)
            {
            }

            public function isGranted(mixed $attribute, mixed $subject = null, ?\Symfony\Component\Security\Core\Authorization\AccessDecision $accessDecision = null): bool
            {
                return \in_array($attribute, $this->granted, true);
            }
        };
        $instances = [new SecretTool()];
        $registry = new Registry();
        new ToolboxMcpLoader(new Toolbox($instances), new PermissionToolAccess($checker))->load($registry);
        $handler = new ReferenceHandler();
        $reference = $registry->getTool('read_salaries');
        $arguments = ['_session' => new Session(new InMemorySessionStore())];

        self::assertSame('Salaires.', $handler->handle($reference, $arguments), 'permis, l\'outil répond');

        $checker->granted = [];

        $refusal = null;
        try {
            $handler->handle($reference, $arguments);
        } catch (\Throwable $refusal) {
        }

        self::assertInstanceOf(ToolCallException::class, $refusal, 'le droit retiré est refusé à l\'appel');
        self::assertSame(McpToolHandler::REFUSED, $refusal->getMessage());
    }

    /**
     * @param list<string> $granted
     */
    private static function granting(array $granted): AuthorizationCheckerInterface
    {
        return new class($granted) implements AuthorizationCheckerInterface {
            /**
             * @param list<string> $granted
             */
            public function __construct(private readonly array $granted)
            {
            }

            public function isGranted(mixed $attribute, mixed $subject = null, ?\Symfony\Component\Security\Core\Authorization\AccessDecision $accessDecision = null): bool
            {
                return \in_array($attribute, $this->granted, true);
            }
        };
    }
}
