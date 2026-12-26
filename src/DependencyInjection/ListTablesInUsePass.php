<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\DependencyInjection;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Donne au contrôle du branchement les tables à chercher dans la base : celles des rangements du
 * paquet encore en place. Un rangement que l'application remplace, par la configuration ou par un
 * service à elle, n'a pas besoin de sa table.
 */
final class ListTablesInUsePass implements CompilerPassInterface
{
    /** Le paramètre où le montage range, pour chaque contrat, le rangement du paquet, sa sorte et ses tables. */
    public const string PARAMETER = 'synapse.stored_tables';

    /**
     * @param string                      $wiring le service qui contrôle le branchement
     * @param string                      $needed la sorte des tables sans lesquelles l'application ne marche pas
     * @param array<string, list<string>> $readBy les contrats dont le rangement est lu dès qu'un service porte cette étiquette
     */
    public function __construct(
        private readonly string $wiring,
        private readonly string $needed,
        private readonly array $readBy,
    ) {
    }

    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasParameter(self::PARAMETER) || !$container->hasDefinition($this->wiring)) {
            return;
        }

        /** @var array<string, array{store: string, kind: string, tables: list<string>}> $stored */
        $stored = $container->getParameter(self::PARAMETER);
        $read = [];
        $tables = [];

        foreach ($this->readBy as $tag => $contracts) {
            if ([] !== $container->findTaggedServiceIds($tag)) {
                $read = [...$read, ...$contracts];
            }
        }

        foreach ($stored as $contract => ['store' => $store, 'kind' => $kind, 'tables' => $names]) {
            $id = $contract;

            while ($container->hasAlias($id)) {
                $id = (string) $container->getAlias($id);
            }

            if ($id === $store) {
                $kind = \in_array($contract, $read, true) ? $this->needed : $kind;
                $tables[$kind] = [...$tables[$kind] ?? [], ...$names];
            }
        }

        $container->getDefinition($this->wiring)->setArgument('$tables', $tables);
        $container->getParameterBag()->remove(self::PARAMETER);
    }
}
