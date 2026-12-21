<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Une réponse arrêtée sur des gestes, gardée le temps que la personne décide : sous quelle clé,
 * pour quel compte, de quel usage, sa forme écrite, et jusqu'à quand elle se reprend.
 */
final readonly class HeldAnswer
{
    /** La longueur la plus grande d'une clé. */
    public const int KEY_LENGTH = 190;

    /**
     * @param string               $key     la clé que l'application choisit pour la retrouver
     * @param string|null          $account le compte pour qui la réponse s'est faite ; seul lui la reprend
     * @param string               $purpose la valeur de l'usage de la réponse
     * @param array<string, mixed> $answer  la forme écrite de la réponse
     */
    public function __construct(
        public string $key,
        public ?string $account,
        public string $purpose,
        public array $answer,
        public \DateTimeImmutable $heldAt,
        public \DateTimeImmutable $expiresAt,
    ) {
        if ('' === $key || \strlen($key) > self::KEY_LENGTH) {
            throw new \InvalidArgumentException(\sprintf('La clé d\'une réponse gardée compte de 1 à %d octets.', self::KEY_LENGTH));
        }
    }

    /**
     * La réponse se reprend encore à cet instant.
     */
    public function stillHeldAt(\DateTimeImmutable $now): bool
    {
        return $now < $this->expiresAt;
    }

    /**
     * La réponse appartient à ce compte ; nul ne vaut que pour une réponse faite sans compte.
     */
    public function belongsTo(?string $account): bool
    {
        return $this->account === $account;
    }
}
