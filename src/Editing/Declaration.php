<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Editing;

use ArnaudMoncondhuy\Synapse\PresetPurpose;
use ArnaudMoncondhuy\Synapse\Purpose;
use ArnaudMoncondhuy\Synapse\Role;
use ArnaudMoncondhuy\Synapse\Stage;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;

/**
 * Ce que l'application déclare à Synapse, jugé contre son code : le fichier de réglages qu'elle
 * livre — préréglages, préréglage de chaque usage et de chaque étage, limites, outils — doit
 * nommer chaque usage du code et rien d'autre, déclarer chaque préréglage que le code nomme, et
 * s'enregistrer sans faute. Un secours qui sait moins que le modèle qu'il remplace, ou un effort de
 * réflexion qu'un modèle ne règle pas, n'est qu'un avertissement.
 */
final class Declaration
{
    /**
     * @param array<string, mixed>  $file        la déclaration, telle que le fichier l'écrit
     * @param class-string<Purpose> $purposes    l'énumération des usages de l'application
     * @param list<string>          $platforms   les plateformes que l'application a branchées
     * @param list<string>          $regional    celles d'entre elles qui appellent chaque modèle dans sa région
     * @param list<string>|null     $tools       les outils de l'application, par leur nom ; nul : ils ne se jugent pas
     * @param list<string>          $protections les protections que l'application déclare, par leur nom
     *
     * @return array{faults: list<string>, warnings: list<string>}
     */
    public static function check(array $file, string $purposes, array $platforms, array $regional, \DateTimeImmutable $today, ?array $tools = null, array $protections = []): array
    {
        try {
            $document = SettingsSchema::normalize(CatalogDefaults::complete($file));
        } catch (InvalidConfigurationException $malformed) {
            return ['faults' => [$malformed->getMessage()], 'warnings' => []];
        }

        $faults = SettingsFaults::of($document, $purposes, $platforms, $regional, $today, $protections);
        $presets = array_keys(\is_array($document['presets'] ?? null) ? $document['presets'] : []);
        $known = static fn (string $preset): bool => \in_array($preset, $presets, true) || null !== Role::tryFrom($preset);
        $declared = \is_array($file['purposes'] ?? null) ? array_map(strval(...), array_keys($file['purposes'])) : [];

        foreach ($purposes::cases() as $case) {
            $value = (string) $case->value;

            if (!\in_array($value, $declared, true)) {
                $faults[] = \sprintf('L\'usage « %s » du code manque à la déclaration : l\'écrire sous purposes, même vide.', $value);
            }

            if ($case instanceof PresetPurpose && null !== $case->preset() && !$known($case->preset())) {
                $faults[] = \sprintf('L\'usage « %s » demande dans le code le préréglage « %s », que la déclaration ne déclare pas sous presets.', $value, $case->preset());
            }

            foreach (Stage::of($case) as $stage) {
                if (null !== $stage->preset && !$known($stage->preset)) {
                    $faults[] = \sprintf('L\'étage « %s » de l\'usage « %s » demande dans le code le préréglage « %s », que la déclaration ne déclare pas sous presets.', $stage->name, $value, $stage->preset);
                }
            }
        }

        foreach (null === $tools ? [] : array_keys(\is_array($file['tools'] ?? null) ? $file['tools'] : []) as $tool) {
            if (!\in_array((string) $tool, $tools ?? [], true)) {
                $faults[] = \sprintf('La déclaration règle l\'outil « %s », que l\'application ne propose pas.', $tool);
            }
        }

        return [
            'faults' => array_values(array_unique($faults)),
            'warnings' => [...SettingsFaults::warnings($document, $today), ...FallbackGaps::warnings($document, $purposes), ...SettingsFaults::thinkingWarnings($document, $purposes)],
        ];
    }
}
