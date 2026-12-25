<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Gateway;

use ArnaudMoncondhuy\Synapse\AddedServer;

/**
 * Le nom sous lequel le journal garde un outil. Le journal ne garde jamais de texte, et deux noms
 * en seraient : celui d'un outil d'un serveur qu'une personne a ajouté porte le nom qu'elle a donné
 * à ce serveur, et celui d'un outil que le modèle demande sans qu'on le lui ait offert peut recopier
 * ce qu'il a lu. L'un et l'autre se gardent sous un nom fixe, que la carte affiche tel quel.
 */
final class LoggedTool
{
    public const string ADDED = 'un outil d\'un serveur ajouté';
    public const string UNKNOWN = 'un outil inconnu';

    /**
     * @param list<string>|null $offered les outils offerts à l'appel, ou nul quand on ne les sait pas
     */
    public static function name(string $name, ?array $offered = null): string
    {
        return match (true) {
            null !== $offered && !\in_array($name, $offered, true) => self::UNKNOWN,
            str_starts_with($name, AddedServer::PREFIX) => self::ADDED,
            default => $name,
        };
    }

    /**
     * Les outils offerts, tels que le journal les garde : chaque nom une fois.
     *
     * @param list<string> $offered
     *
     * @return list<string>
     */
    public static function offered(array $offered): array
    {
        return array_values(array_unique(array_map(static fn (string $name): string => self::name($name), $offered)));
    }

    /**
     * Les outils demandés, dans l'ordre, tels que le journal les garde.
     *
     * @param list<string> $called
     * @param list<string> $offered
     *
     * @return list<string>
     */
    public static function called(array $called, array $offered): array
    {
        return array_map(static fn (string $name): string => self::name($name, $offered), $called);
    }
}
