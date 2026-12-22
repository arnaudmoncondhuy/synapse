<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Conversation;

use Symfony\AI\Platform\Message\Content\Audio;
use Symfony\AI\Platform\Message\Content\ContentInterface;
use Symfony\AI\Platform\Message\Content\Document;
use Symfony\AI\Platform\Message\Content\File;
use Symfony\AI\Platform\Message\Content\Image;

/**
 * Les fichiers qui se joignent à la discussion : ce qu'ils pèsent au plus, les types admis, et ce
 * qu'un fichier devient dans un message. La fenêtre et l'API du téléphone suivent la même règle ;
 * un worker ou une commande s'en sert de même, hors de toute requête ({@see content()}).
 *
 * Les images, les PDF et — pour le téléphone — les sons sont admis d'office. L'application en admet
 * d'autres (`synapse.chat.files.types`) : un type que le paquet ne connaît pas devient un fichier
 * générique, gardé et rendu tel quel.
 */
final readonly class ChatFiles
{
    public const int MAX_BYTES = 10 * 1024 * 1024;

    /** Ce qui admet tous les types. */
    public const string ANY = '*/*';

    public const string NOT_ACCEPTED = 'Ce fichier ne peut pas être joint : seules les images (JPEG, PNG, GIF, WebP) et les PDF de 10 Mo au plus le peuvent.';

    public const string NOT_ACCEPTED_WITH_SOUNDS = 'Ce fichier ne peut pas être joint : seuls les images (JPEG, PNG, GIF, WebP), les PDF et les sons (MP3, M4A, AAC, Ogg, Opus, WebM, WAV, FLAC) de 10 Mo au plus le peuvent.';

    public const string TOO_HEAVY = 'Ce fichier ne peut pas être joint : il est vide, abîmé, ou pèse plus de %s.';

    public const string NOT_THIS_TYPE = 'Ce fichier ne peut pas être joint : les fichiers de ce type ne sont pas admis ici.';

    /** Les types admis partout, et ce que chacun devient pour le modèle. */
    private const array DOCUMENTS = [
        'image/jpeg' => Image::class,
        'image/png' => Image::class,
        'image/gif' => Image::class,
        'image/webp' => Image::class,
        'application/pdf' => Document::class,
    ];

    /** Les sons, qu'une application de téléphone peut joindre en plus : un vocal enregistré. */
    private const array SOUNDS = [
        'audio/mpeg' => Audio::class,
        'audio/mp4' => Audio::class,
        'audio/x-m4a' => Audio::class,
        'audio/aac' => Audio::class,
        'audio/ogg' => Audio::class,
        'audio/opus' => Audio::class,
        'audio/webm' => Audio::class,
        'audio/wav' => Audio::class,
        'audio/x-wav' => Audio::class,
        'audio/flac' => Audio::class,
    ];

    /**
     * @param int          $maxBytes ce qu'un fichier pèse au plus, en octets
     * @param list<string> $types    les types admis en plus : « text/plain », « text/* », ou {@see ANY}
     */
    public function __construct(
        private ?FileReading $reading = null,
        public int $maxBytes = self::MAX_BYTES,
        private array $types = [],
    ) {
    }

    /**
     * Un fichier du disque, tel qu'il entre dans un message.
     *
     * @param string $path   où il est
     * @param string $name   son nom, tel que la personne l'a choisi
     * @param bool   $sounds les sons sont admis aussi
     * @param string $read   ce que l'application y a déjà lu : ce texte part au modèle à la place du fichier
     *
     * @throws FileRefused quand il pèse trop ou que son type n'est pas admis
     */
    public function content(string $path, string $name, bool $sounds = true, string $read = ''): ContentInterface
    {
        $size = is_file($path) ? filesize($path) : false;

        if (false === $size || $size > $this->maxBytes) {
            throw $this->refusal($sounds, \sprintf(self::TOO_HEAVY, self::weight($this->maxBytes)));
        }

        $format = self::typeOf((string) mime_content_type($path), $name);

        if (!$this->admits($format, $sounds)) {
            throw $this->refusal($sounds, self::NOT_THIS_TYPE);
        }

        $class = (self::DOCUMENTS + self::SOUNDS)[$format] ?? File::class;
        // Le chemin ne sert qu'à garder le nom du fichier.
        $content = new $class((string) file_get_contents($path), $format, $name);
        $read = trim($read);

        return '' !== $read ? new ReadFile($content, $read) : ($this->reading?->read($content) ?? $content);
    }

    /**
     * Le type tiré du contenu, sauf qu'un son M4A ou AAC ressemble à une vidéo MP4 : le nom du
     * fichier tranche alors pour le son.
     */
    public static function typeOf(string $detected, string $name): string
    {
        return \in_array($detected, ['video/mp4', 'application/mp4'], true) && \in_array(strtolower(pathinfo($name, \PATHINFO_EXTENSION)), ['m4a', 'aac', 'mp4a'], true)
            ? 'audio/mp4'
            : $detected;
    }

    /**
     * Les types admis, d'office et par l'application.
     *
     * @param bool $sounds avec les sons, qu'une application de téléphone peut joindre
     *
     * @return list<string>
     */
    public function accepted(bool $sounds = false): array
    {
        return array_values(array_unique([...array_keys($sounds ? self::DOCUMENTS + self::SOUNDS : self::DOCUMENTS), ...$this->types]));
    }

    /**
     * Si le paquet connaît ce type : lui seul s'ouvre dans la page, un autre se télécharge.
     */
    public static function known(string $format): bool
    {
        return \array_key_exists($format, self::DOCUMENTS + self::SOUNDS);
    }

    private function admits(string $format, bool $sounds): bool
    {
        return array_any($this->accepted($sounds), static fn (string $type): bool => $type === $format || self::ANY === $type || (str_ends_with($type, '/*') && str_starts_with($format, substr($type, 0, -1))));
    }

    /**
     * Sans réglage, la phrase dit tout ce qui est admis ; avec, ce qui a manqué à ce fichier.
     */
    private function refusal(bool $sounds, string $reason): FileRefused
    {
        if (self::MAX_BYTES !== $this->maxBytes || [] !== $this->types) {
            return new FileRefused($reason);
        }

        return new FileRefused($sounds ? self::NOT_ACCEPTED_WITH_SOUNDS : self::NOT_ACCEPTED);
    }

    private static function weight(int $bytes): string
    {
        [$unit, $size] = $bytes >= 1024 * 1024 ? ['Mo', $bytes / (1024 * 1024)] : ['Ko', $bytes / 1024];

        return str_replace('.', ',', (string) round($size, 1)).' '.$unit;
    }
}
