<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit\Bridge;

use ArnaudMoncondhuy\Synapse\Agent\GuardedToolbox;
use ArnaudMoncondhuy\Synapse\Agent\WebBrowser;
use ArnaudMoncondhuy\Synapse\Bridge\Mcp\McpToolHandler;
use ArnaudMoncondhuy\Synapse\Bridge\Mcp\ToolboxMcpLoader;
use ArnaudMoncondhuy\Synapse\Bridge\Security\PermissionToolAccess;
use ArnaudMoncondhuy\Synapse\CallContext;
use ArnaudMoncondhuy\Synapse\Editing\SettingsSchema;
use ArnaudMoncondhuy\Synapse\Feature;
use ArnaudMoncondhuy\Synapse\FeatureChoice;
use ArnaudMoncondhuy\Synapse\Features;
use ArnaudMoncondhuy\Synapse\Gateway\GestureQuota;
use ArnaudMoncondhuy\Synapse\McpCall;
use ArnaudMoncondhuy\Synapse\McpCallAccount;
use ArnaudMoncondhuy\Synapse\McpCalls;
use ArnaudMoncondhuy\Synapse\SettingsVersion;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryFeatureChoices;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryGestures;
use ArnaudMoncondhuy\Synapse\Testing\InMemorySettingsStore;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\Tool\BrokenTool;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\Tool\DeleteNoteTool;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\Tool\LookUpTool;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\Tool\RecallTool;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\Tool\RefusingTool;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\Tool\SecretTool;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\Tool\TakeMessageTool;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\Tool\UndeclaredTool;
use ArnaudMoncondhuy\Synapse\Tool\AskPersonTool;
use ArnaudMoncondhuy\Synapse\Tool\BrowseWebTool;
use ArnaudMoncondhuy\Synapse\ToolPlaces;
use Mcp\Capability\Registry;
use Mcp\Capability\Registry\ReferenceHandler;
use Mcp\Exception\ToolCallException;
use Mcp\Server\Session\InMemorySessionStore;
use Mcp\Server\Session\Session;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Toolbox\Toolbox;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Platform\Tool\ExecutionReference;
use Symfony\AI\Platform\Tool\Tool;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManager;
use Symfony\Component\Security\Core\Authorization\AuthorizationChecker;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Authorization\Voter\RoleVoter;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Core\User\InMemoryUserProvider;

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

    public function testAWakeBorrowsTheRightsOfThePersonItWorksForAndNoneOfAnUnknownAccount(): void
    {
        $users = new InMemoryUserProvider(['compta@essai' => ['password' => '', 'roles' => ['ROLE_ACCOUNTING']], 'anne@essai' => ['password' => '', 'roles' => ['ROLE_USER']]]);
        $access = new PermissionToolAccess(new AuthorizationChecker(new TokenStorage(), new AccessDecisionManager([new RoleVoter()])), [], $users);

        self::assertTrue($access->allowsFor('compta@essai', 'read_salaries', SecretTool::class));
        self::assertFalse($access->allowsFor('anne@essai', 'read_salaries', SecretTool::class));
        self::assertFalse($access->allowsFor('inconnu@essai', 'read_salaries', SecretTool::class));
        self::assertTrue($access->allowsFor('inconnu@essai', 'look_up', LookUpTool::class), 'un outil ouvert à tous le reste');
        self::assertFalse(new PermissionToolAccess(self::granting(['ROLE_ACCOUNTING']))->allowsFor('compta@essai', 'read_salaries', SecretTool::class), 'sans fournisseur de comptes, aucun droit ne se prête');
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

    public function testTheMcpServerNeverOffersTheToolThatReadsAPage(): void
    {
        $registry = new Registry();
        $reads = new Tool(new ExecutionReference(BrowseWebTool::class), WebBrowser::TOOL, 'Lit une page.');
        $toolbox = self::createStub(ToolboxInterface::class);
        $toolbox->method('getTools')->willReturn([$reads]);

        new ToolboxMcpLoader($toolbox, new PermissionToolAccess())->load($registry);

        self::assertSame([], $registry->getTools()->references, 'il n\'ouvre que les adresses d\'une conversation');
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
        $calls = self::calls();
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

    public function testARefusalAToolWritesForTheClientReachesItAsWrittenAndTheApplicationNamesTheAccountOfTheCall(): void
    {
        $calls = self::calls();
        $tool = new RefusingTool();
        $account = new class implements McpCallAccount {
            public function account(): string
            {
                return 'compte-7';
            }
        };
        $registry = new Registry();
        new ToolboxMcpLoader(new Toolbox([$tool]), new PermissionToolAccess(), calls: $calls, tokens: new TokenStorage(), callAccount: $account)->load($registry);

        try {
            new ReferenceHandler()->handle($registry->getTool('keep_fact'), ['fact' => 'x', '_session' => new Session(new InMemorySessionStore())]);
            self::fail('l\'outil refuse');
        } catch (ToolCallException $refusal) {
            self::assertSame('Cette clé ne fait que lire : elle ne retient aucun fait.', $refusal->getMessage());
        }

        self::assertSame(['compte-7'], $tool->accounts, 'l\'outil reçoit le compte que l\'application donne');
        self::assertSame('compte-7', $calls->kept[0]->account, 'le relevé garde ce compte, pas celui du jeton');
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

    /**
     * @return McpCalls&object{kept: list<McpCall>}
     */
    private static function calls(): McpCalls
    {
        return new class implements McpCalls {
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

            public function countSince(string $account, \DateTimeImmutable $since): int
            {
                return \count(array_filter($this->kept, static fn (McpCall $call): bool => $call->account === $account && $call->calledAt >= $since && McpCall::REFUSED !== $call->outcome));
            }
        };
    }

    public function testAnMcpAgentIsBrakedAfterItsCallsOfTheMinuteForThePersonItSpeaksFor(): void
    {
        $calls = self::calls();
        $clock = new MockClock('2026-12-18 10:00:00');
        $tokens = new TokenStorage();
        $settings = new InMemorySettingsStore();
        $settings->add(new SettingsVersion('v1', $clock->now(), 'test', null, self::document(['ceilings' => ['mcp_per_minute' => 2]])));
        $registry = new Registry();
        new ToolboxMcpLoader(new Toolbox([new LookUpTool()]), new PermissionToolAccess(), calls: $calls, clock: $clock, tokens: $tokens, settings: $settings)->load($registry);
        $handler = new ReferenceHandler();
        $session = ['_session' => new Session(new InMemorySessionStore())];
        $call = static function (string $account) use ($tokens, $handler, $registry, $session): ?string {
            $tokens->setToken(new UsernamePasswordToken(new InMemoryUser($account, null), 'mcp'));
            try {
                $handler->handle($registry->getTool('look_up'), ['name' => 'Durand'] + $session);

                return null;
            } catch (\Throwable $failure) {
                return $failure instanceof ToolCallException ? $failure->getMessage() : $failure::class;
            }
        };

        $told = [$call('anne'), $call('anne'), $call('anne'), $call('paul')];
        $clock->modify('+61 seconds');
        $told[] = $call('anne');

        self::assertSame([null, null, McpToolHandler::TOO_FAST, null, null], $told);
        self::assertSame(McpCall::REFUSED, $calls->kept[2]->outcome, 'le refus s\'inscrit, sans compter dans le frein');
    }

    public function testTheLimitOfAnActionHoldsForAnMcpAgentTooAndTheSameCountServesBoth(): void
    {
        $calls = self::calls();
        $clock = new MockClock('2026-12-18 10:00:00');
        $tokens = new TokenStorage();
        $tokens->setToken(new UsernamePasswordToken(new InMemoryUser('anne', null), 'mcp'));
        $settings = new InMemorySettingsStore();
        $settings->add(new SettingsVersion('v1', $clock->now(), 'test', null, self::document(['ceilings' => ['gestures' => ['look_up' => ['max' => 2]]]])));
        $quota = new GestureQuota(new InMemoryGestures(), $settings, $clock);
        $quota->record('look_up', 'anne');
        $registry = new Registry();
        $tool = new LookUpTool();
        new ToolboxMcpLoader(new Toolbox([$tool]), new PermissionToolAccess(), calls: $calls, clock: $clock, tokens: $tokens, settings: $settings, quota: $quota)->load($registry);
        $call = static fn (): mixed => new ReferenceHandler()->handle($registry->getTool('look_up'), ['name' => 'Durand', '_session' => new Session(new InMemorySessionStore())]);

        $call();
        self::assertSame(2, $quota->count('look_up', 'anne'), 'un appel du serveur MCP se compte');

        try {
            $call();
            self::fail('Le deuxième appel devait être refusé.');
        } catch (ToolCallException $refusal) {
            self::assertSame(\sprintf(McpToolHandler::GESTURE_LIMIT, 'look_up'), $refusal->getMessage());
        }

        self::assertSame(['Durand'], $tool->asked);
        self::assertSame(McpCall::REFUSED, $calls->kept[1]->outcome);
    }

    public function testAnMcpToolOfAFeatureSwitchedOffForThePersonIsRefusedToHer(): void
    {
        $clock = new MockClock('2026-12-18 10:00:00');
        $tokens = new TokenStorage();
        $settings = new InMemorySettingsStore();
        $settings->add(new SettingsVersion('v1', $clock->now(), 'test', null, self::document(['features' => ['memory' => 'choice']])));
        $choices = new InMemoryFeatureChoices();
        $choices->choose(new FeatureChoice('anne', Feature::Memory, false, $clock->now()));
        $registry = new Registry();
        new ToolboxMcpLoader(new Toolbox([new RecallTool()]), new PermissionToolAccess(), clock: $clock, tokens: $tokens, features: new Features($settings, $choices))->load($registry);
        $handler = new ReferenceHandler();
        $session = ['_session' => new Session(new InMemorySessionStore())];
        $call = static function (string $account) use ($tokens, $handler, $registry, $session): mixed {
            $tokens->setToken(new UsernamePasswordToken(new InMemoryUser($account, null), 'mcp'));
            try {
                return $handler->handle($registry->getTool('recall'), $session);
            } catch (\Throwable $failure) {
                return $failure instanceof ToolCallException ? $failure->getMessage() : $failure::class;
            }
        };

        self::assertSame([McpToolHandler::SWITCHED_OFF, 'Notes relues'], [$call('anne'), $call('paul')]);
    }

    public function testAToolTheAdminSwitchedOffIsNeitherShownToTheAssistantNorOfferedNorRunByMcp(): void
    {
        $settings = new InMemorySettingsStore();
        $settings->add(new SettingsVersion('v1', new \DateTimeImmutable(), 'test', null, self::document(['tools' => ['look_up' => 'off']])));
        $features = new Features($settings, new InMemoryFeatureChoices());
        $toolbox = new Toolbox([new LookUpTool(), new DeleteNoteTool()]);
        $shown = static fn (?Features $features): array => array_map(static fn ($tool): string => $tool->getName(), new GuardedToolbox($toolbox, new PermissionToolAccess(), null, $features, new CallContext('anne'))->getTools());

        self::assertNotContains('look_up', $shown($features), 'l\'assistant ne voit pas un outil coupé');
        self::assertContains('delete_note', $shown($features), 'les autres restent proposés');
        self::assertContains('look_up', $shown(new Features(new InMemorySettingsStore(), new InMemoryFeatureChoices())), 'sans réglage, rien n\'est coupé');

        $registry = new Registry();
        new ToolboxMcpLoader($toolbox, new PermissionToolAccess(), features: $features)->load($registry);
        self::assertNull($this->registered($registry, 'look_up'), 'le serveur MCP ne l\'offre pas');
        self::assertNotNull($this->registered($registry, 'delete_note'));
    }

    public function testAnMcpToolSwitchedOffAfterTheListWasLoadedIsStillRefused(): void
    {
        $settings = new InMemorySettingsStore();
        $settings->add(new SettingsVersion('v1', new \DateTimeImmutable(), 'test', null, self::document([])));
        $registry = new Registry();
        new ToolboxMcpLoader(new Toolbox([new LookUpTool()]), new PermissionToolAccess(), tokens: new TokenStorage(), features: new Features($settings, new InMemoryFeatureChoices()))->load($registry);
        $settings->add(new SettingsVersion('v2', new \DateTimeImmutable(), 'test', null, self::document(['tools' => ['look_up' => 'off']])));

        try {
            new ReferenceHandler()->handle($registry->getTool('look_up'), ['name' => 'Anne', '_session' => new Session(new InMemorySessionStore())]);
            self::fail('l\'appel aurait dû être refusé');
        } catch (ToolCallException $refusal) {
            self::assertSame(McpToolHandler::SWITCHED_OFF, $refusal->getMessage());
        }
    }

    private function registered(Registry $registry, string $name): ?object
    {
        try {
            return $registry->getTool($name);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param array<string, mixed> $extra
     *
     * @return array<string, mixed>
     */
    private static function document(array $extra): array
    {
        return SettingsSchema::normalize(['currency' => 'USD', 'roles' => ['light' => ['model' => 'm']], 'models' => ['m' => ['platform' => 'mock', 'family' => 'claude', 'prices' => [['since' => '2026-01-01', 'currency' => 'USD', 'input' => 1.0, 'output' => 1.0]]]]] + $extra);
    }
}
