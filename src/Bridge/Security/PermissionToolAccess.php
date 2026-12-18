<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Security;

use ArnaudMoncondhuy\Synapse\LendsRights;
use ArnaudMoncondhuy\Synapse\ToolAccess;
use ArnaudMoncondhuy\Synapse\ToolPermission;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Authorization\UserAuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Core\User\UserProviderInterface;

/**
 * Les droits d'un outil, d'après l'attribut {@see ToolPermission} de sa classe ou la configuration,
 * accordés par la sécurité de Symfony.
 *
 * Un outil ouvert à tous déclare {@see ToolPermission::ANYONE}. Un outil qui ne déclare rien est
 * fermé — l'application refuse d'ailleurs de démarrer avec lui —, et un droit est refusé quand
 * l'application n'a pas de sécurité pour l'accorder : un droit qu'on ne sait pas vérifier ne se
 * suppose pas.
 *
 * Pour un réveil, les droits sont ceux du compte, retrouvé par le fournisseur de comptes de
 * l'application : le compte d'un réveil est alors l'identifiant que ce fournisseur connaît.
 */
final class PermissionToolAccess implements ToolAccess, LendsRights
{
    /** @var array<string, ?string> */
    private array $permissions = [];

    /**
     * @param array<string, string>                     $byName le droit d'un outil, par son nom, quand sa classe ne le
     *                                                          déclare pas : un outil du paquet, par exemple
     * @param UserProviderInterface<UserInterface>|null $users  retrouve le compte d'un réveil
     */
    public function __construct(
        private readonly ?AuthorizationCheckerInterface $authorization = null,
        private readonly array $byName = [],
        private readonly ?UserProviderInterface $users = null,
    ) {
    }

    public function allowsFor(string $account, string $tool, string $class): bool
    {
        $attribute = $this->byName[$tool] ?? $this->permissionOf($class);

        if (ToolPermission::ANYONE === $attribute) {
            return true;
        }

        if (null === $attribute || null === $this->users || !$this->authorization instanceof UserAuthorizationCheckerInterface) {
            return false;
        }

        try {
            $user = $this->users->loadUserByIdentifier($account);
        } catch (UserNotFoundException) {
            return false;
        }

        return $this->authorization->isGrantedForUser($user, $attribute, $tool);
    }

    public function allows(string $tool, string $class): bool
    {
        $attribute = $this->byName[$tool] ?? $this->permissionOf($class);

        if (ToolPermission::ANYONE === $attribute) {
            return true;
        }

        return null !== $attribute && null !== $this->authorization && $this->authorization->isGranted($attribute, $tool);
    }

    private function permissionOf(string $class): ?string
    {
        if (!\array_key_exists($class, $this->permissions)) {
            $attributes = class_exists($class) ? new \ReflectionClass($class)->getAttributes(ToolPermission::class) : [];
            $this->permissions[$class] = [] === $attributes ? null : $attributes[0]->newInstance()->attribute;
        }

        return $this->permissions[$class];
    }
}
