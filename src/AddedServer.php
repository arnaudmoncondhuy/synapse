<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Un serveur MCP qu'une personne a ajouté pour son compte seul, tel qu'il se range. Son adresse
 * entière et tout ce qui l'ouvre sont dans `$sealed`, chiffrés par {@see SecretSeal}.
 */
final readonly class AddedServer
{
    /** Ce qui précède le nom de tout outil d'un serveur ajouté, et le nom de ce serveur. */
    public const string PREFIX = 'own_';

    /**
     * @param string                  $slug        son nom court, unique pour le compte : minuscules et chiffres
     * @param string                  $title       le nom que la personne lui donne
     * @param string                  $address     l'origine de son adresse, « https://hôte », la seule partie gardée en clair
     * @param \DateTimeImmutable|null $connectedAt la dernière connexion faite
     */
    public function __construct(
        public string $id,
        public string $account,
        public string $slug,
        public string $title,
        public string $address,
        public AddedServerState $state,
        #[\SensitiveParameter]
        public string $sealed,
        public \DateTimeImmutable $createdAt,
        public ?\DateTimeImmutable $connectedAt = null,
    ) {
        if ('' === $account || \strlen($account) > 190) {
            throw new \InvalidArgumentException('Le compte d\'un serveur ajouté compte de 1 à 190 octets.');
        }

        if (1 !== preg_match('/^[a-z0-9]{1,20}$/', $slug)) {
            throw new \InvalidArgumentException('Le nom court d\'un serveur ajouté s\'écrit en minuscules et chiffres, 20 au plus.');
        }
    }

    /**
     * Son nom dans les accords et le relevé des appels.
     */
    public function name(): string
    {
        return self::PREFIX.$this->slug;
    }

    /**
     * Ce qui précède le nom de chacun de ses outils. Un nom court n'a pas de « _ » : le préfixe d'un
     * serveur n'est jamais le début de celui d'un autre.
     */
    public function prefix(): string
    {
        return $this->name().'_';
    }

    public function with(AddedServerState $state, #[\SensitiveParameter] string $sealed, ?\DateTimeImmutable $connectedAt): self
    {
        return new self($this->id, $this->account, $this->slug, $this->title, $this->address, $state, $sealed, $this->createdAt, $connectedAt);
    }
}
