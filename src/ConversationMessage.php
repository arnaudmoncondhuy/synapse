<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Un message d'une conversation, à sa place dans le fil.
 *
 * Son contenu est la forme écrite du message : du texte, des pièces jointes, les outils que
 * l'assistant appelle ou ce qu'un outil lui répond. Elle se garde telle quelle et se relit pour
 * reconstruire la conversation. Les données que l'application y joint (`data`) sont à elle : le
 * modèle ne les relit jamais.
 *
 * Le texte du message, ses données jointes et le nom de leurs clés se tirent du contenu : la table
 * des messages les garde à part, pour qu'on cherche dans les fils sans relire chaque contenu.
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

    /**
     * La clé que porte un message de la personne quand sa réponse a été confiée à la file d'une
     * application qui en accepte plusieurs à la fois : elle attend tant que `failure` y est nul, elle
     * a manqué quand il porte une phrase, et la clé s'en va quand elle est faite.
     */
    public const string HANDED = 'handed';

    /**
     * La clé que porte un message de la personne pendant que sa réponse se fait hors de la requête :
     * le texte déjà écrit, vide quand la réponse commence ou recommence. Elle s'en va avec la fin de
     * la réponse.
     */
    public const string WRITING = 'writing';

    /**
     * La clé que porte la réponse d'un outil qui a lu une page web : les étapes de la lecture (`steps`),
     * l'adresse et le titre de la dernière page (`url`, `title`). L'image de la page est parmi ses
     * fichiers.
     */
    public const string PAGE = 'page';

    /** Ce que montre un message chiffré qui ne se déchiffre pas. */
    public const string UNREADABLE = 'Ce message ne peut plus être lu : il est chiffré, et l\'application n\'a plus de quoi l\'ouvrir.';

    /** Ce que pèsent au plus, en JSON, les données qu'une application joint à un message. */
    public const int DATA_BYTES = 65_536;

    /**
     * Le texte du message, à plat : les parties de texte d'un message de la personne, une par ligne,
     * ou le texte d'une réponse ; rien pour la réponse d'un outil. Ses pièces jointes n'y sont pas,
     * ni ce qui en a été lu.
     */
    public string $text;

    /**
     * Les données jointes, nulles sans elles.
     *
     * @var array<mixed>|null
     */
    private ?array $attachedData;

    /**
     * Le nom des clés des données jointes dont la valeur n'est pas nulle, en liste JSON ; nul sans
     * elles.
     */
    public ?string $dataKeys;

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

        $this->text = self::textOf($role, $content);
        $data = $content['data'] ?? null;
        $this->attachedData = \is_array($data) && [] !== $data ? $data : null;
        $keys = array_map(strval(...), array_keys(array_filter($this->attachedData ?? [], static fn (mixed $value): bool => null !== $value)));
        $this->dataKeys = [] === $keys ? null : (string) json_encode($keys, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
    }

    /**
     * Un message chiffré qui ne se déchiffre pas : il garde sa place, son auteur et sa date, et dit
     * qu'il ne peut plus être lu.
     */
    public static function closed(string $id, string $conversation, int $position, MessageRole $role, \DateTimeImmutable $createdAt): self
    {
        return new self($id, $conversation, $position, $role, ['unreadable' => true] + match ($role) {
            MessageRole::User => ['parts' => [['type' => 'text', 'text' => self::UNREADABLE]]],
            MessageRole::Assistant => ['text' => self::UNREADABLE],
            MessageRole::Tool => [],
        }, $createdAt);
    }

    /**
     * Si ce message, chiffré, n'a pas pu se déchiffrer.
     */
    public function unreadable(): bool
    {
        return true === ($this->content['unreadable'] ?? null);
    }

    /**
     * Le texte d'un message de ce rôle, tiré de son contenu ({@see $text}).
     *
     * @param array<string, mixed> $content
     */
    public static function textOf(MessageRole $role, array $content): string
    {
        return match ($role) {
            MessageRole::User => implode("\n", array_filter(array_map(
                static fn (mixed $part): string => \is_array($part) && 'text' === ($part['type'] ?? null) && \is_string($part['text'] ?? null) ? $part['text'] : '',
                \is_array($content['parts'] ?? null) ? array_values($content['parts']) : [],
            ), static fn (string $text): bool => '' !== $text)),
            MessageRole::Assistant => \is_string($content['text'] ?? null) ? $content['text'] : '',
            MessageRole::Tool => '',
        };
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
     * Les fichiers rangés avec le message, par leur place parmi ses parties : ceux que la personne a
     * joints, ou ceux qu'un calcul a produits.
     *
     * @return array<int, array<mixed>>
     */
    public function files(): array
    {
        if (MessageRole::Assistant === $this->role) {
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
     * Les données que l'application a jointes au message, de quelque rôle qu'il soit ; vide sans
     * elles.
     *
     * @return array<mixed>
     */
    public function data(): array
    {
        return $this->attachedData ?? [];
    }

    /**
     * Si la personne a dicté ce message : sa voix, écrite par son appareil.
     */
    public function dictated(): bool
    {
        return MessageRole::User === $this->role && true === ($this->content['dictated'] ?? null);
    }

    /**
     * Si la réponse à ce message, confiée à la file, attend encore d'être faite.
     */
    public function awaitsAnswer(): bool
    {
        return \is_array($this->content[self::HANDED] ?? null) && null === $this->answerFailure();
    }

    /**
     * La phrase qui dit pourquoi la réponse confiée à la file pour ce message a manqué ; nulle sans
     * échec.
     */
    public function answerFailure(): ?string
    {
        $handed = $this->content[self::HANDED] ?? null;

        return \is_array($handed) && \is_string($handed['failure'] ?? null) ? $handed['failure'] : null;
    }

    /**
     * Le texte déjà écrit de la réponse à ce message, pendant qu'elle se fait hors de la requête ; nul
     * quand rien ne s'en donne.
     */
    public function writing(): ?string
    {
        $writing = $this->content[self::WRITING] ?? null;

        return MessageRole::User === $this->role && \is_string($writing) ? $writing : null;
    }

    /**
     * Le même message, avec ces données jointes à la place des siennes ; vides, il n'en a plus.
     *
     * @param array<mixed> $data
     */
    public function withData(array $data): self
    {
        $content = $this->content;
        unset($content['data']);

        return $this->withContent([] === $data ? $content : ['data' => $data] + $content);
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
