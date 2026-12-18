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
 */
final readonly class ToolPlaces
{
    public const string MCP = 'mcp';

    /**
     * @param array<string, list<string>> $places pour chaque outil, par son nom, les endroits où il est proposé
     */
    public function __construct(
        private array $places = [],
    ) {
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

        $tools = array_keys(array_filter($this->places, static fn (array $places): bool => \in_array($place, $places, true)));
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
        $places = array_values(array_unique(array_merge(...array_values($this->places))));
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
}
