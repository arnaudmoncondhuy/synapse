<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Gateway;

use ArnaudMoncondhuy\Synapse\Editing\KnownModels;
use ArnaudMoncondhuy\Synapse\NeedsAbilities;
use Symfony\AI\Platform\Message\Content\Audio;
use Symfony\AI\Platform\Message\Content\ContentInterface;
use Symfony\AI\Platform\Message\Content\Document;
use Symfony\AI\Platform\Message\Content\DocumentUrl;
use Symfony\AI\Platform\Message\Content\File;
use Symfony\AI\Platform\Message\Content\Image;
use Symfony\AI\Platform\Message\Content\ImageUrl;
use Symfony\AI\Platform\Message\Content\Video;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\MessageInterface;
use Symfony\AI\Platform\Message\ToolCallMessage;
use Symfony\AI\Platform\Message\UserMessage;

/**
 * Ce qu'un appel porte, au-delà de son texte : les fichiers des messages, les outils offerts. Un
 * fichier d'avant le dernier message de la personne est ancien : l'appel part sans lui quand le
 * modèle ne sait pas le lire.
 *
 * @internal
 */
final readonly class Carried
{
    /**
     * @param list<string>      $needs   ce que le modèle doit savoir faire pour servir l'appel, dans les mots du catalogue
     * @param bool              $files   l'appel porte des fichiers depuis le dernier message de la personne, joints par elle ou montrés par un outil
     * @param list<string>      $wished  ce qu'il faudrait savoir faire en plus pour lire les fichiers anciens que la personne a joints, les plus récents d'abord
     * @param list<string|null> $earlier ce que demande de savoir faire chaque fichier ancien, joint ou montré ; nul quand rien n'est à savoir
     */
    public function __construct(
        public array $needs = [],
        public bool $files = false,
        public array $wished = [],
        private array $earlier = [],
    ) {
    }

    /**
     * @param array<mixed>|string|object $input
     * @param array<string, mixed>       $options
     */
    public static function by(array|string|object $input, array $options): self
    {
        $needs = [] === ($options['tools'] ?? []) ? [] : [NeedsAbilities::TOOLS];
        $files = false;
        $wished = [];
        $earlier = [];
        $messages = $input instanceof MessageBag ? $input->getMessages() : [];
        $last = self::lastAsked($messages);

        foreach ($messages as $place => $message) {
            $joined = $message instanceof UserMessage;

            foreach ($joined || $message instanceof ToolCallMessage ? $message->getContent() : [] as $part) {
                if (!self::isFile($part)) {
                    continue;
                }

                $need = self::needOf($part);

                if ($place < $last) {
                    $earlier[] = $need;
                    $wished = $joined && null !== $need ? [$need, ...$wished] : $wished;
                } else {
                    $files = true;
                    $needs = $joined && null !== $need ? [...$needs, $need] : $needs;
                }
            }
        }

        $needs = array_values(array_unique($needs));

        return new self($needs, $files, array_values(array_diff(array_unique($wished), $needs)), $earlier);
    }

    /**
     * Si l'appel porte encore quelque chose — un outil, un fichier — quand il part à ce modèle.
     */
    public function reaches(string $model): bool
    {
        return \in_array(NeedsAbilities::TOOLS, $this->needs, true) || $this->filesReach($model);
    }

    /**
     * Si un fichier au moins part à ce modèle, les anciens qu'il ne sait pas lire retirés.
     */
    public function filesReach(string $model): bool
    {
        return $this->files || array_any($this->earlier, static fn (?string $need): bool => self::readable($need, $model));
    }

    /**
     * La conversation, chaque fichier remplacé par ce qu'en dit $told : tous ou, pour un modèle, les
     * anciens qu'il ne sait pas lire.
     *
     * @param \Closure(ContentInterface): ContentInterface $told
     */
    public static function without(MessageBag $messages, \Closure $told, ?string $model = null): MessageBag
    {
        $all = $messages->getMessages();
        $last = self::lastAsked($all);
        $kept = [];

        foreach ($all as $place => $message) {
            $gone = static fn (ContentInterface $part): bool => self::isFile($part) && (null === $model || ($place < $last && !self::readable(self::needOf($part), $model)));

            if (($message instanceof UserMessage || $message instanceof ToolCallMessage) && array_any($message->getContent(), $gone)) {
                $parts = array_map(static fn (ContentInterface $part): ContentInterface => $gone($part) ? $told($part) : $part, $message->getContent());
                $message = $message instanceof UserMessage ? new UserMessage(...$parts) : Message::ofToolCall($message->getToolCall(), ...$parts);
            }

            $kept[] = $message;
        }

        return $kept === $all ? $messages : new MessageBag(...$kept)->withId($messages->getId());
    }

    /**
     * La place du dernier message de la personne.
     *
     * @param array<int, MessageInterface> $messages
     */
    private static function lastAsked(array $messages): int
    {
        return array_key_last(array_filter($messages, static fn (MessageInterface $message): bool => $message instanceof UserMessage)) ?? 0;
    }

    private static function readable(?string $need, string $model): bool
    {
        return null === $need || KnownModels::mayDo($model, [$need]);
    }

    private static function isFile(ContentInterface $part): bool
    {
        return $part instanceof File || $part instanceof ImageUrl || $part instanceof DocumentUrl;
    }

    private static function needOf(ContentInterface $part): ?string
    {
        return match (true) {
            $part instanceof Image, $part instanceof ImageUrl => NeedsAbilities::IMAGE,
            $part instanceof Document && 'application/pdf' === $part->getFormat(), $part instanceof DocumentUrl => NeedsAbilities::PDF,
            $part instanceof Audio => NeedsAbilities::AUDIO,
            $part instanceof Video => NeedsAbilities::VIDEO,
            default => null,
        };
    }
}
