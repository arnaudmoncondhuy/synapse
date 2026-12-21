<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Les sortes de preuves que les faits connaissent : les trois du paquet, et celles que
 * l'application déclare. La sorte d'une preuve fixe son rang de fiabilité ; le paquet ne connaît
 * pas les sortes du métier d'une application, qui les déclare.
 *
 * Les trois du paquet : les mots de la personne (`said`) et le texte qu'elle a accepté (`accepted`),
 * que seul le code écrit, et une page trouvée sur internet (`web`), qui désigne son adresse.
 */
final class EvidenceKinds
{
    public const string SAID = 'said';

    public const string ACCEPTED = 'accepted';

    public const string WEB = 'web';

    /** @var array<string, EvidenceKind> */
    private array $kinds;

    /**
     * @param list<EvidenceKind> $declared les sortes de l'application
     */
    public function __construct(array $declared = [])
    {
        $this->kinds = [
            self::SAID => new EvidenceKind(self::SAID, Reliability::Person, false, 'ses mots'),
            self::ACCEPTED => new EvidenceKind(self::ACCEPTED, Reliability::Person, false, 'proposé par l\'assistant, accepté par la personne'),
            self::WEB => new EvidenceKind(self::WEB, Reliability::Others, true, 'une page trouvée sur internet'),
        ];

        foreach ($declared as $kind) {
            if (isset($this->kinds[$kind->name])) {
                throw new \InvalidArgumentException(\sprintf('La sorte de preuve « %s » est déjà connue : une application ne la redéclare pas.', $kind->name));
            }

            $this->kinds[$kind->name] = $kind;
        }
    }

    /**
     * Les sortes telles que la configuration les déclare, par leur nom.
     *
     * @param array<string, array{rank: string, source?: bool, label?: ?string}> $declared
     */
    public static function declared(array $declared): self
    {
        $kinds = [];

        foreach ($declared as $name => $kind) {
            $rank = Reliability::named($kind['rank']) ?? throw new \InvalidArgumentException(\sprintf('Le rang de la sorte de preuve « %s » vaut « person », « life » ou « others ».', $name));
            $kinds[] = new EvidenceKind($name, $rank, $kind['source'] ?? false, $kind['label'] ?? '');
        }

        return new self($kinds);
    }

    public function find(string $name): ?EvidenceKind
    {
        return $this->kinds[$name] ?? null;
    }

    /**
     * @return list<EvidenceKind>
     */
    public function all(): array
    {
        return array_values($this->kinds);
    }

    /**
     * Une preuve de cette sorte, vérifiée : une sorte connue, un texte, la source qu'elle doit
     * désigner, et pour une page, une adresse web.
     *
     * @throws FactRefused
     */
    public function proof(string $kind, string $text, ?string $source = null): Evidence
    {
        $known = $this->kinds[$kind] ?? throw FactRefused::because(\sprintf('Sorte de preuve inconnue : « %s » (attendu : %s).', $kind, implode(', ', array_keys($this->kinds))));
        $text = Evidence::cut($text);
        $source = null === $source || '' === trim($source) ? null : trim($source);

        if ('' === $text) {
            throw FactRefused::because('Une preuve dit ce qu\'elle montre : son texte est vide.');
        }

        if ($known->needsSource && null === $source) {
            throw FactRefused::because(\sprintf('Une preuve « %s » désigne sa source.', $kind));
        }

        if (null !== $source && mb_strlen($source) > Evidence::MAX_SOURCE) {
            throw FactRefused::because('La source d\'une preuve est trop longue.');
        }

        if (self::WEB === $kind && !self::isWebAddress((string) $source)) {
            throw FactRefused::because('Une page trouvée sur internet donne son adresse web, en http ou https.');
        }

        return new Evidence($kind, $text, $source, $known->rank);
    }

    /**
     * Une preuve telle qu'elle a été gardée. Une sorte que l'application ne déclare plus compte au
     * dernier rang : ce qu'on ne sait plus juger n'est pas cru sur parole.
     *
     * @param array<array-key, mixed> $stored
     */
    public function stored(array $stored): Evidence
    {
        $kind = \is_string($stored['kind'] ?? null) ? $stored['kind'] : '';

        return new Evidence(
            $kind,
            \is_string($stored['text'] ?? null) ? $stored['text'] : '',
            \is_string($stored['source'] ?? null) && '' !== $stored['source'] ? $stored['source'] : null,
            $this->kinds[$kind]->rank ?? Reliability::Others,
            \is_string($stored['proved'] ?? null) ? $stored['proved'] : null,
        );
    }

    private static function isWebAddress(string $url): bool
    {
        $scheme = strtolower((string) parse_url($url, \PHP_URL_SCHEME));

        return \in_array($scheme, ['http', 'https'], true) && false !== filter_var($url, \FILTER_VALIDATE_URL) && '' !== (string) parse_url($url, \PHP_URL_HOST);
    }
}
