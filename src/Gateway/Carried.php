<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Gateway;

use ArnaudMoncondhuy\Synapse\NeedsAbilities;
use Symfony\AI\Platform\Message\Content\Audio;
use Symfony\AI\Platform\Message\Content\ContentInterface;
use Symfony\AI\Platform\Message\Content\Document;
use Symfony\AI\Platform\Message\Content\DocumentUrl;
use Symfony\AI\Platform\Message\Content\File;
use Symfony\AI\Platform\Message\Content\Image;
use Symfony\AI\Platform\Message\Content\ImageUrl;
use Symfony\AI\Platform\Message\Content\Video;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\ToolCallMessage;
use Symfony\AI\Platform\Message\UserMessage;

/**
 * Ce qu'un appel porte, au-delà de son texte : les fichiers des messages, les outils offerts.
 *
 * @internal
 */
final readonly class Carried
{
    /**
     * @param list<string> $needs            ce que le modèle doit savoir faire pour le prendre, dans les mots du catalogue
     * @param bool         $files            l'appel porte des fichiers, joints par la personne ou montrés par un outil
     * @param bool         $onlyEarlierFiles les fichiers joints par la personne le sont tous à des messages d'avant le dernier
     */
    public function __construct(
        public array $needs = [],
        public bool $files = false,
        public bool $onlyEarlierFiles = false,
    ) {
    }

    /**
     * @param array<mixed>|string|object $input
     * @param array<string, mixed>       $options
     */
    public static function by(array|string|object $input, array $options): self
    {
        $needs = [] === ($options['tools'] ?? []) ? [] : [NeedsAbilities::TOOLS];
        $joined = false;
        $shown = false;
        $last = false;

        foreach ($input instanceof MessageBag ? $input->getMessages() : [] as $message) {
            if ($message instanceof UserMessage) {
                $last = array_any($message->getContent(), self::isFile(...));
                $joined = $joined || $last;
                $needs = [...$needs, ...array_map(self::needOf(...), $message->getContent())];
            } elseif ($message instanceof ToolCallMessage) {
                $shown = $shown || array_any($message->getContent(), self::isFile(...));
            }
        }

        return new self(array_values(array_unique(array_filter($needs))), $joined || $shown, $joined && !$last);
    }

    public function isSomething(): bool
    {
        return $this->files || [] !== $this->needs;
    }

    /**
     * Ce que le modèle doit encore savoir faire quand les fichiers sont retirés.
     *
     * @return list<string>
     */
    public function withoutFiles(): array
    {
        return array_values(array_intersect($this->needs, [NeedsAbilities::TOOLS]));
    }

    public static function isFile(ContentInterface $part): bool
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
