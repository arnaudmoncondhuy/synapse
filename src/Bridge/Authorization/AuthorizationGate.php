<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Authorization;

use ArnaudMoncondhuy\Authorization\Authorizer;
use ArnaudMoncondhuy\Authorization\InsufficientProof;
use ArnaudMoncondhuy\Authorization\MissingConfirmation;
use ArnaudMoncondhuy\Authorization\MissingPermission;
use ArnaudMoncondhuy\Authorization\Permission;
use ArnaudMoncondhuy\Authorization\Scope\SystemIdentity;
use ArnaudMoncondhuy\Synapse\Actor;
use ArnaudMoncondhuy\Synapse\Gate;
use ArnaudMoncondhuy\Synapse\UnknownActor;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Core\User\UserProviderInterface;

/**
 * Le juge des droits d'une application qui déclare ses droits sur ses cas d'usage.
 *
 * L'identité d'un acteur est celle du compte que le fournisseur de l'application rend pour son
 * identifiant, personne ou compte de service : le moteur n'invente ni compte ni rôle. Un outil
 * est permis quand l'identité en place a tous les droits des cas d'usage qu'il reçoit.
 *
 * @phpstan-type PermissionReference array{class-string<Permission>, string}
 */
final readonly class AuthorizationGate implements Gate
{
    /**
     * @param UserProviderInterface<\Symfony\Component\Security\Core\User\UserInterface> $accounts
     * @param array<string, list<PermissionReference>>                                   $permissions les droits que chaque outil réclame,
     *                                                                                                par nom d'outil : la classe de
     *                                                                                                l'énumération, et le nom du cas
     */
    public function __construct(
        private SystemIdentity $identity,
        private Authorizer $authorizer,
        private UserProviderInterface $accounts,
        private array $permissions,
        private TokenStorageInterface $tokens,
    ) {
    }

    public function during(Actor $actor, \Closure $work): mixed
    {
        try {
            $account = $this->accounts->loadUserByIdentifier($actor->identifier);
        } catch (UserNotFoundException) {
            throw UnknownActor::of($actor->identifier);
        }

        return $this->identity->run(new UsernamePasswordToken($account, 'synapse', $account->getRoles()), $work);
    }

    public function actor(): ?Actor
    {
        $account = $this->tokens->getToken()?->getUser();

        return null === $account ? null : Actor::person($account->getUserIdentifier());
    }

    public function refusalOf(string $tool): ?string
    {
        foreach ($this->permissions[$tool] ?? [] as [$class, $case]) {
            $permission = \constant($class.'::'.$case);
            \assert($permission instanceof Permission);

            if (!$this->authorizer->can($permission)) {
                return \sprintf('le compte au nom duquel tu agis n\'a pas le droit « %s »', $permission->id());
            }
        }

        return null;
    }

    public function refusalIn(\Throwable $failure): ?string
    {
        return match (true) {
            $failure instanceof MissingPermission => \sprintf('le compte au nom duquel tu agis n\'a pas le droit « %s »', $failure->permission->id()),
            $failure instanceof InsufficientProof, $failure instanceof MissingConfirmation => 'cette action exige qu\'une personne prouve qui elle est ou confirme elle-même son geste : une personne doit la faire depuis son écran',
            default => null,
        };
    }
}
