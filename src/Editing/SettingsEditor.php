<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Editing;

use ArnaudMoncondhuy\Synapse\Purpose;
use ArnaudMoncondhuy\Synapse\SettingsRejected;
use ArnaudMoncondhuy\Synapse\SettingsStore;
use ArnaudMoncondhuy\Synapse\SettingsVersion;
use Psr\Clock\ClockInterface;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Uid\Uuid;

/**
 * Le seul chemin pour enregistrer des réglages : il les juge en entier, et n'écrit qu'une version
 * qui permet à chaque usage de l'application de partir et d'être compté.
 */
final readonly class SettingsEditor
{
    /**
     * @param class-string<Purpose> $purposes
     * @param list<string>          $platforms les plateformes que l'application a branchées
     * @param list<string>          $regional  celles d'entre elles qui appellent chaque modèle dans sa région
     */
    public function __construct(
        private SettingsStore $store,
        private string $purposes,
        private array $platforms,
        private ClockInterface $clock,
        private array $regional = [],
    ) {
    }

    /**
     * @param array<string, mixed> $document les réglages, tels qu'un écran ou un fichier les donne
     * @param string               $author   qui enregistre : l'identifiant d'un compte, ou « console:… »
     *
     * @throws SettingsRejected
     */
    public function save(array $document, string $author, ?string $note = null): SettingsVersion
    {
        if ('' === trim($author)) {
            throw SettingsRejected::of(['Une version des réglages dit qui l\'enregistre.']);
        }

        $normalized = $this->judge($document);
        $version = new SettingsVersion(Uuid::v7()->toRfc4122(), $this->clock->now(), $author, $note, $normalized);
        $this->store->add($version);

        return $version;
    }

    /**
     * Les fautes des réglages en vigueur au regard du code d'aujourd'hui : un usage ajouté depuis
     * leur enregistrement peut demander un rôle qu'ils ne règlent pas.
     *
     * @return list<string>
     */
    public function faultsOfCurrent(): array
    {
        $current = $this->store->current();

        if (null === $current) {
            return ['Aucun réglage n\'est encore enregistré.'];
        }

        return SettingsFaults::of(SettingsSchema::normalize($current->document), $this->purposes, $this->platforms, $this->regional, $this->clock->now());
    }

    /**
     * Ce qu'il faut savoir des réglages en vigueur sans qu'ils cessent de servir : un modèle
     * bientôt retiré, par exemple.
     *
     * @return list<string>
     */
    public function warningsOfCurrent(): array
    {
        $current = $this->store->current();

        return null === $current ? [] : SettingsFaults::warnings(SettingsSchema::normalize($current->document), $this->clock->now());
    }

    /**
     * @param array<string, mixed> $document
     *
     * @return array<string, mixed>
     *
     * @throws SettingsRejected
     */
    private function judge(array $document): array
    {
        try {
            $normalized = SettingsSchema::normalize($document);
        } catch (InvalidConfigurationException $malformed) {
            throw SettingsRejected::of([$malformed->getMessage()]);
        }

        $faults = SettingsFaults::of($normalized, $this->purposes, $this->platforms, $this->regional, $this->clock->now());

        if ([] !== $faults) {
            throw SettingsRejected::of($faults);
        }

        return $normalized;
    }
}
