<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\DependencyInjection;

use ArnaudMoncondhuy\Synapse\NoteStore;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\LogicException;

/**
 * Refuse un agent qui tient des notes dans une application qui n'a nulle part où les ranger.
 */
final class RefuseMissingNoteStorePass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasParameter(AgentServices::MEMORY_PARAMETER)) {
            return;
        }

        /** @var list<string> $agents */
        $agents = $container->getParameter(AgentServices::MEMORY_PARAMETER);
        $container->getParameterBag()->remove(AgentServices::MEMORY_PARAMETER);

        if ([] === $agents || $container->has(NoteStore::class)) {
            return;
        }

        throw new LogicException(\sprintf("Ces agents tiennent des notes, et le moteur n'a nulle part où les ranger : %s.\nAucun service ne tient le contrat « %s ». Installer Doctrine (doctrine/doctrine-bundle), dont le magasin se monte seul, ou déclarer un service sous ce nom.", implode(', ', $agents), NoteStore::class));
    }
}
