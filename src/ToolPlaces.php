<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Où chaque outil est proposé : l'application nomme ses endroits — « assistant_projet »,
 * « lecture_mails » — et place chaque outil dans un ou plusieurs d'entre eux, sous
 * `synapse.tool_places`.
 *
 * Sans placement déclaré, chaque outil est proposé partout, et seuls les droits trient. Avec un
 * placement, l'application ne démarre pas tant qu'un outil n'est placé nulle part ou qu'un nom
 * placé n'est celui d'aucun outil. L'endroit {@see self::MCP} est celui du serveur MCP.
 *
 * Un serveur MCP distant (`synapse.mcp_clients`) se place en entier : ses outils ne sont connus
 * qu'en le lisant, et {@see self::in()} rend pour lui son nom d'endroit, {@see self::server()},
 * que l'assistant reconnaît dans la liste des outils permis.
 */
final readonly class ToolPlaces
{
    public const string MCP = 'mcp';

    /** Ce qui précède le nom d'un serveur distant dans une liste d'outils permis. */
    public const string SERVER = 'server:';

    /**
     * Le nom, dans une liste d'endroits ou d'outils permis, de tous les serveurs que la personne a
     * ajoutés elle-même ; aucun serveur déclaré ne peut le porter.
     */
    public const string ADDED = 'added-by-person';

    /**
     * @param array<string, list<string>> $places  pour chaque outil, par son nom, les endroits où il est proposé
     * @param array<string, list<string>> $servers pour chaque serveur MCP distant, par son nom, les endroits où ses outils sont proposés
     */
    public function __construct(
        private array $places = [],
        private array $servers = [],
    ) {
    }

    /**
     * Le nom qui permet, dans une liste d'outils permis, tous les outils de ce serveur distant.
     */
    public static function server(string $server): string
    {
        return self::SERVER.$server;
    }

    /**
     * Si l'application a placé ses outils.
     */
    public function declared(): bool
    {
        return [] !== $this->places;
    }

    /**
     * @return list<string>|null les outils proposés à cet endroit, ou nul quand rien n'est placé et que tout est proposé partout
     */
    public function in(string $place): ?array
    {
        if (!$this->declared()) {
            return null;
        }

        $tools = [
            ...array_keys(array_filter($this->places, static fn (array $places): bool => \in_array($place, $places, true))),
            ...array_map(self::server(...), array_map(strval(...), array_keys(array_filter($this->servers, static fn (array $places): bool => \in_array($place, $places, true))))),
        ];
        sort($tools);

        return array_map(strval(...), $tools);
    }

    /**
     * @return list<string> les endroits où cet outil est proposé
     */
    public function of(string $tool): array
    {
        return $this->places[$tool] ?? [];
    }

    /**
     * @return list<string> tous les endroits nommés, dans l'ordre alphabétique
     */
    public function places(): array
    {
        $places = array_values(array_unique(array_merge(...array_values($this->places), ...array_values($this->servers))));
        sort($places);

        return $places;
    }

    /**
     * Si cet outil est proposé à cet endroit.
     */
    public function offers(string $tool, string $place): bool
    {
        return !$this->declared() || \in_array($place, $this->of($tool), true);
    }

    /**
     * Si les outils de ce serveur distant sont proposés à cet endroit.
     */
    public function offersServer(string $server, string $place): bool
    {
        return !$this->declared() || \in_array($place, $this->servers[$server] ?? [], true);
    }
}
