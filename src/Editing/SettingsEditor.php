<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Editing;

use ArnaudMoncondhuy\Synapse\NoSettings;
use ArnaudMoncondhuy\Synapse\Purpose;
use ArnaudMoncondhuy\Synapse\SettingsRejected;
use ArnaudMoncondhuy\Synapse\SettingsStore;
use ArnaudMoncondhuy\Synapse\SettingsVersion;
use Psr\Clock\ClockInterface;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Uid\Uuid;

/**
 * Le seul chemin pour enregistrer des réglages : il les juge en entier, et n'écrit qu'une version
 * qui permet à chaque usage de l'application de partir et d'être compté. La famille et les prix
 * qu'un modèle du catalogue ne dit pas s'écrivent dans la version ({@see CatalogDefaults}).
 */
final readonly class SettingsEditor
{
    /**
     * @param class-string<Purpose> $purposes
     * @param list<string>          $platforms   les plateformes que l'application a branchées
     * @param list<string>          $regional    celles d'entre elles qui appellent chaque modèle dans sa région
     * @param list<string>          $protections les protections que l'application déclare, par leur nom
     */
    public function __construct(
        private SettingsStore $store,
        private string $purposes,
        private array $platforms,
        private ClockInterface $clock,
        private array $regional = [],
        private array $protections = [],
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
            return [NoSettings::yet()->getMessage()];
        }

        return SettingsFaults::of(SettingsSchema::normalize($current->document), $this->purposes, $this->platforms, $this->regional, $this->clock->now(), $this->protections);
    }

    /**
     * Ce qu'il faut savoir des réglages en vigueur sans qu'ils cessent de servir : un modèle
     * bientôt retiré, un modèle de secours qui ne sait pas faire ce que fait celui qu'il remplace, ou
     * un effort de réflexion demandé à un modèle qui ne le règle pas.
     *
     * @return list<string>
     */
    public function warningsOfCurrent(): array
    {
        $current = $this->store->current();

        if (null === $current) {
            return [];
        }

        $document = SettingsSchema::normalize($current->document);

        return [...SettingsFaults::warnings($document, $this->clock->now()), ...FallbackGaps::warnings($document, $this->purposes), ...SettingsFaults::thinkingWarnings($document, $this->purposes)];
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
            $normalized = SettingsSchema::normalize(CatalogDefaults::complete($document));
        } catch (InvalidConfigurationException $malformed) {
            throw SettingsRejected::of([self::told($malformed->getMessage())]);
        }

        $faults = SettingsFaults::of($normalized, $this->purposes, $this->platforms, $this->regional, $this->clock->now(), $this->protections);

        if ([] !== $faults) {
            throw SettingsRejected::of($faults);
        }

        /** @var array<string, mixed> $kept */
        $kept = SettingsSchema::withoutActiveProtections($normalized);

        return $kept;
    }

    /**
     * Redit en français les refus de forme les plus courants, en gardant l'aide du réglage.
     */
    private static function told(string $message): string
    {
        $parts = explode("\nHint: ", $message, 2);
        $fault = $parts[0];
        $hint = $parts[1] ?? null;
        $fault = (string) preg_replace_callback(
            '/^Invalid type for path "settings\.([^"]+)"\. Expected "([^"]+)".*$/s',
            static fn (array $match): string => \sprintf('« %s » n\'a pas la bonne forme : %s.', $match[1], match (true) {
                str_contains($match[2], 'int') => 'un nombre entier est attendu',
                str_contains($match[2], 'float') || str_contains($match[2], 'numeric') => 'un nombre est attendu',
                default => 'une autre sorte de valeur est attendue',
            }),
            $fault,
        );
        $fault = (string) preg_replace('/^The value (\S+) is too small for path "settings\.([^"]+)"\. Should be greater than or equal to (\S+)$/', '« $2 » vaut au moins $3, pas $1.', $fault);

        $fault = (string) preg_replace_callback(
            '/^The value (\S+) is too big for path "settings\.([^"]+)"\. Should be less than or equal to (\S+)$/',
            static fn (array $match): string => \sprintf('« %s » vaut au plus %s, pas %s.', $match[2], number_format((float) $match[3], 0, ',', ' '), $match[1]),
            $fault,
        );

        return null === $hint ? $fault : $fault.' '.$hint;
    }
}
