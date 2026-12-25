<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Ce qui a lancé le travail en cours : une commande de la crontab, un message traité, une page
 * demandée, ou un nom que l'application pose elle-même. Le journal en garde le nom pour chaque
 * appel, et la carte des pages de suivi le compare aux déclencheurs que les tâches déclarent.
 *
 * Elle ne porte que des noms, jamais un contenu : le nom d'une classe, d'une commande, d'une route,
 * d'un cas.
 */
final readonly class Origin
{
    /** La longueur que le journal garde d'un nom. */
    public const int NAME_LENGTH = 190;

    /** La longueur que le journal garde d'un cas. */
    public const int CASE_LENGTH = 64;

    /**
     * @param string      $name   la commande, la classe du message, la route ou le nom posé
     * @param string|null $case   le cas précis, quand un même déclencheur en a plusieurs : le moment d'un réveil
     * @param string|null $parent ce qui l'a lancé lui-même : le travail qui a envoyé le message, ou celui qui l'enveloppe
     */
    public function __construct(
        public string $name,
        public ?string $case = null,
        public ?string $parent = null,
    ) {
    }

    public function withCase(?string $case): self
    {
        return new self($this->name, self::bounded($case, self::CASE_LENGTH), $this->parent);
    }

    /**
     * Un nom tel que le journal le garde : sans espaces autour, coupé à sa longueur, nul s'il est vide.
     */
    public static function bounded(?string $value, int $length = self::NAME_LENGTH): ?string
    {
        if (null === $value) {
            return null;
        }

        $value = trim($value);

        return '' === $value ? null : mb_substr($value, 0, $length);
    }
}
