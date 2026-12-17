<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Security;

use ArnaudMoncondhuy\Synapse\ToolAccess;
use ArnaudMoncondhuy\Synapse\ToolPermission;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * Les droits d'un outil, d'après l'attribut {@see ToolPermission} de sa classe ou la configuration,
 * accordés par la sécurité de Symfony.
 *
 * Un outil sans attribut est ouvert. Un outil qui en déclare un est fermé quand l'application n'a
 * pas de sécurité pour l'accorder : un droit qu'on ne sait pas vérifier ne se suppose pas.
 */
final class PermissionToolAccess implements ToolAccess
{
    /** @var array<string, ?string> */
    private array $permissions = [];

    /**
     * @param array<string, string> $byName le droit d'un outil, par son nom, quand sa classe ne le
     *                                      déclare pas : un outil du paquet, par exemple
     */
    public function __construct(
        private readonly ?AuthorizationCheckerInterface $authorization = null,
        private readonly array $byName = [],
    ) {
    }

    public function allows(string $tool, string $class): bool
    {
        $attribute = $this->byName[$tool] ?? $this->permissionOf($class);

        if (null === $attribute) {
            return true;
        }

        return null !== $this->authorization && $this->authorization->isGranted($attribute, $tool);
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
