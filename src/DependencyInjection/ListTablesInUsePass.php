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
     * @param string $wiring le service qui contrôle le branchement
     */
    public function __construct(
        private readonly string $wiring,
    ) {
    }

    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasParameter(self::PARAMETER) || !$container->hasDefinition($this->wiring)) {
            return;
        }

        /** @var array<string, array{store: string, kind: string, tables: list<string>}> $stored */
        $stored = $container->getParameter(self::PARAMETER);
        $tables = [];

        foreach ($stored as $contract => ['store' => $store, 'kind' => $kind, 'tables' => $names]) {
            $id = $contract;

            while ($container->hasAlias($id)) {
                $id = (string) $container->getAlias($id);
            }

            if ($id === $store) {
                $tables[$kind] = [...$tables[$kind] ?? [], ...$names];
            }
        }

        $container->getDefinition($this->wiring)->setArgument('$tables', $tables);
        $container->getParameterBag()->remove(self::PARAMETER);
    }
}
