<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit;

use ArnaudMoncondhuy\Authorization\Authorizer;
use ArnaudMoncondhuy\Authorization\MissingPermission;
use ArnaudMoncondhuy\Authorization\Permission;
use ArnaudMoncondhuy\Authorization\Scope\SystemIdentity;
use ArnaudMoncondhuy\Synapse\Actor;
use ArnaudMoncondhuy\Synapse\Bridge\Authorization\AuthorizationGate;
use ArnaudMoncondhuy\Synapse\DependencyInjection\RegisterAgentToolsPass;
use ArnaudMoncondhuy\Synapse\DependencyInjection\RegisterToolPermissionsPass;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\Library\LendTool;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\Library\LendUseCase;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\Library\LoanPermission;
use ArnaudMoncondhuy\Synapse\UnknownActor;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\User\InMemoryUserProvider;

/**
 * Le juge livré : au nom de qui il fait tourner un travail, et ce qu'il refuse.
 */
final class AuthorizationGateTest extends TestCase
{
    private TokenStorage $tokens;

    protected function setUp(): void
    {
        $this->tokens = new TokenStorage();
    }

    public function testTheWorkRunsUnderTheAccountOfItsActorThenTheIdentityIsGivenBack(): void
    {
        $gate = $this->gate();

        $roles = $gate->during(Actor::person('claire'), fn (): array => $this->tokens->getToken()?->getRoleNames() ?? []);

        self::assertSame(['ROLE_LIBRARIAN'], $roles);
        self::assertNull($this->tokens->getToken());
    }

    public function testTheActorInPlaceIsTheAccountOfTheMoment(): void
    {
        $gate = $this->gate();

        $during = $gate->during(Actor::person('claire'), static fn (): ?Actor => $gate->actor());

        self::assertSame('claire', $during?->identifier);
        self::assertNull($gate->actor(), 'Hors de tout travail et de toute session, personne n\'est en place.');
    }

    public function testAnActorTheApplicationDoesNotKnowIsRefused(): void
    {
        $this->expectException(UnknownActor::class);

        $this->gate()->during(Actor::person('nobody'), static fn (): null => null);
    }

    public function testAToolIsRefusedWhenTheAccountLacksARightOfItsUseCase(): void
    {
        $gate = $this->gate();

        $asClaire = $gate->during(Actor::person('claire'), static fn (): ?string => $gate->refusalOf('lend_book'));
        $asBruno = $gate->during(Actor::person('bruno'), static fn (): ?string => $gate->refusalOf('lend_book'));

        self::assertNull($asClaire);
        self::assertSame('le compte au nom duquel tu agis n\'a pas le droit « loan.lend »', $asBruno);
        self::assertNull($gate->refusalOf('search_catalog'), 'Un outil qui ne réclame aucun droit est permis.');
    }

    public function testARefusalRaisedByAUseCaseIsRecognised(): void
    {
        $gate = $this->gate();

        self::assertSame('le compte au nom duquel tu agis n\'a pas le droit « loan.lend »', $gate->refusalIn(MissingPermission::of(LoanPermission::Lend)));
        self::assertNull($gate->refusalIn(new \DomainException('Plus aucun exemplaire.')));
    }

    public function testTheRightsOfAToolAreDeducedFromTheUseCasesItReceives(): void
    {
        $container = new ContainerBuilder();
        $container->register(RegisterToolPermissionsPass::AUTHORIZATION_GATE, AuthorizationGate::class)->setArguments([null, null, null, []]);
        $container->register(LendUseCase::class);
        $container->register(LendTool::class)->addTag(RegisterAgentToolsPass::TOOL_TAG, ['name' => 'lend_book']);

        (new RegisterToolPermissionsPass())->process($container);

        self::assertSame(
            ['lend_book' => [[LoanPermission::class, 'Lend']]],
            $container->getDefinition(RegisterToolPermissionsPass::AUTHORIZATION_GATE)->getArgument(3),
        );
        self::assertSame([RegisterAgentToolsPass::TOOL_TAG], $container->getParameter('authorization.surface_tags'));
    }

    private function gate(): AuthorizationGate
    {
        $tokens = $this->tokens;

        // Le droit de prêter n'est accordé qu'au rôle de bibliothécaire.
        $authorizer = new class($tokens) implements Authorizer {
            public function __construct(private readonly TokenStorage $tokens)
            {
            }

            public function can(Permission $permission): bool
            {
                return \in_array('ROLE_LIBRARIAN', $this->tokens->getToken()?->getRoleNames() ?? [], true);
            }

            public function require(Permission $permission): void
            {
                if (!$this->can($permission)) {
                    throw MissingPermission::of($permission);
                }
            }
        };

        return new AuthorizationGate(
            new SystemIdentity($tokens),
            $authorizer,
            new InMemoryUserProvider(['claire' => ['roles' => ['ROLE_LIBRARIAN']], 'bruno' => ['roles' => ['ROLE_VOLUNTEER']]]),
            ['lend_book' => [[LoanPermission::class, 'Lend']]],
            $tokens,
        );
    }
}
