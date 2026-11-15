<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\DependencyInjection;

use ArnaudMoncondhuy\Synapse\Engine\Synapse;
use ArnaudMoncondhuy\Synapse\RunQueue;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Donne au moteur sa file et le répartiteur d'événements de l'application, quand elle en a.
 *
 * La file livrée ne se monte que si Messenger est allumé ; une application qui a déclaré la
 * sienne sous le contrat la garde.
 */
final class RegisterRunQueuePass implements CompilerPassInterface
{
    private const string MESSENGER_QUEUE = 'synapse.queue.messenger';

    public function process(ContainerBuilder $container): void
    {
        if ($container->hasDefinition(self::MESSENGER_QUEUE)) {
            if (!$container->has(MessageBusInterface::class)) {
                $container->removeDefinition(self::MESSENGER_QUEUE);
            } elseif (!$container->has(RunQueue::class)) {
                $container->setAlias(RunQueue::class, self::MESSENGER_QUEUE);
            }
        }

        $synapse = $container->getDefinition(Synapse::class);

        if ($container->has(RunQueue::class)) {
            $synapse->setArgument(6, new Reference(RunQueue::class));
        }

        if ($container->has('event_dispatcher')) {
            $synapse->setArgument(7, new Reference('event_dispatcher'));
        }
    }
}
