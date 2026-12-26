<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Une note que l'assistant relit à chaque réponse et prend pour acquise : un fait de la mémoire
 * ({@see Fact}) vu par la mémoire simple, avec sa certitude et d'où il vient.
 *
 * Une note pour la personne porte son compte et pas de sujet ; une note pour un sujet porte le
 * sujet, et le compte de qui l'a retenue reste dans l'auteur.
 */
final readonly class Memory
{
    public const int MAX_LENGTH = 2000;

    /** Le plus de notes qu'une réponse relit, les plus récentes d'abord. */
    public const int RECALLED = 50;

    public function __construct(
        public string $id,
        public MemoryScope $scope,
        public ?string $account,
        public ?string $subject,
        public string $text,
        public MemoryOrigin $origin,
        public ?string $author,
        public \DateTimeImmutable $at,
        public FactCertainty $certainty = FactCertainty::Sure,
        public Reliability $reliability = Reliability::Person,
    ) {
        if (MemoryScope::Person === $scope && (null === $account || null !== $subject)) {
            throw new \InvalidArgumentException('Une note pour la personne porte son compte, et aucun sujet.');
        }

        if (MemoryScope::Subject === $scope && (null === $subject || null !== $account)) {
            throw new \InvalidArgumentException('Une note pour un sujet porte ce sujet, et aucun compte.');
        }

        if ('' === trim($text) || mb_strlen($text) > self::MAX_LENGTH) {
            throw new \InvalidArgumentException(\sprintf('Une note compte de 1 à %d caractères.', self::MAX_LENGTH));
        }
    }

    /**
     * Le texte d'une note tel qu'il se range : sans ses secrets, sans blancs autour, coupé.
     */
    public static function textOf(string $text): string
    {
        return SecretMask::cut(SecretMask::hide(trim(str_replace(["\r\n", "\r"], "\n", Fence::undisguised($text)))), self::MAX_LENGTH);
    }
}
