<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Un message d'une conversation, à sa place dans le fil.
 *
 * Son contenu est la forme écrite du message : du texte, des pièces jointes, les outils que
 * l'assistant appelle ou ce qu'un outil lui répond. Elle se garde telle quelle et se relit pour
 * reconstruire la conversation.
 */
final readonly class ConversationMessage
{
    /** Les parties d'un message qui sont des fichiers, et portent leur contenu dans « data ». */
    public const array FILES = ['image', 'document', 'audio', 'file'];

    /** Le type de la partie qui cite un fichier de l'application, sans le copier. */
    public const string REFERENCE = 'reference';

    /**
     * La place du son d'une réponse dite à voix haute, rangé comme une pièce jointe de son message :
     * avant toutes les parties.
     */
    public const int VOICE = -1;

    /** Ce que pèsent au plus, en JSON, les données qu'une application joint à un message. */
    public const int DATA_BYTES = 65_536;

    /**
     * @param int                  $position la place du message dans le fil, à partir de 0
     * @param array<string, mixed> $content
     */
    public function __construct(
        public string $id,
        public string $conversation,
        public int $position,
        public MessageRole $role,
        public array $content,
        public \DateTimeImmutable $createdAt,
    ) {
        if ($position < 0) {
            throw new \InvalidArgumentException('La place d\'un message dans le fil commence à 0.');
        }
    }

    /**
     * Les parties du message, à leur place : celle qui désigne ses pièces jointes.
     *
     * @return list<array<mixed>>
     */
    public function parts(): array
    {
        $parts = $this->content['parts'] ?? [];

        return \is_array($parts) ? array_values(array_filter($parts, \is_array(...))) : [];
    }

    /**
     * Les fichiers que la personne a joints, par leur place parmi les parties du message.
     *
     * @return array<int, array<mixed>>
     */
    public function files(): array
    {
        if (MessageRole::User !== $this->role) {
            return [];
        }

        return array_filter($this->parts(), static fn (array $part): bool => \in_array($part['type'] ?? null, self::FILES, true));
    }

    /**
     * Les fichiers de l'application que le message cite, sans les avoir copiés.
     *
     * @return list<array{reference: string, name: string, format: string}>
     */
    public function references(): array
    {
        if (MessageRole::User !== $this->role) {
            return [];
        }

        $references = [];

        foreach ($this->parts() as $part) {
            if (self::REFERENCE === ($part['type'] ?? null) && \is_string($part['reference'] ?? null) && '' !== $part['reference']) {
                $references[] = ['reference' => $part['reference'], 'name' => \is_string($part['name'] ?? null) ? $part['name'] : '', 'format' => \is_string($part['format'] ?? null) ? $part['format'] : ''];
            }
        }

        return $references;
    }

    /**
     * Le son de la réponse dite à voix haute, gardé avec elle : son nom et son type, et son contenu
     * quand il a été lu. Nul pour un message qui n'en a pas.
     *
     * @return array<mixed>|null
     */
    public function voice(): ?array
    {
        $voice = MessageRole::Assistant === $this->role ? ($this->content['voice'] ?? null) : null;

        return \is_array($voice) ? $voice : null;
    }

    /**
     * La phrase que la réponse dit à voix haute, quand elle a été écrite pour être dite.
     */
    public function spoken(): ?string
    {
        $spoken = MessageRole::Assistant === $this->role ? ($this->content['spoken'] ?? null) : null;

        return \is_string($spoken) && '' !== $spoken ? $spoken : null;
    }

    /**
     * Si l'application a écrit ce message elle-même, sans le moteur.
     */
    public function posted(): bool
    {
        return MessageRole::Assistant === $this->role && true === ($this->content['posted'] ?? null);
    }

    /**
     * Les données que l'application a jointes au message qu'elle a écrit ; vide sans elles.
     *
     * @return array<mixed>
     */
    public function data(): array
    {
        $data = $this->posted() ? ($this->content['data'] ?? null) : null;

        return \is_array($data) ? $data : [];
    }

    /**
     * Le même message, avec ce contenu à la place du sien.
     *
     * @param array<string, mixed> $content
     */
    public function withContent(array $content): self
    {
        return new self($this->id, $this->conversation, $this->position, $this->role, $content, $this->createdAt);
    }

    /**
     * Le même message, avec ces parties à la place des siennes.
     *
     * @param list<array<mixed>> $parts
     */
    public function withParts(array $parts): self
    {
        return new self($this->id, $this->conversation, $this->position, $this->role, ['parts' => $parts] + $this->content, $this->createdAt);
    }
}
