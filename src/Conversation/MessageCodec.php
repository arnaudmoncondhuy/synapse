<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Conversation;

use ArnaudMoncondhuy\Synapse\Agent\ComputedResult;
use ArnaudMoncondhuy\Synapse\Agent\OutsideText;
use ArnaudMoncondhuy\Synapse\Agent\ReadPage;
use ArnaudMoncondhuy\Synapse\Agent\ReadText;
use ArnaudMoncondhuy\Synapse\ConversationMessage;
use ArnaudMoncondhuy\Synapse\Fence;
use ArnaudMoncondhuy\Synapse\FileReference;
use ArnaudMoncondhuy\Synapse\ImageMetadata;
use ArnaudMoncondhuy\Synapse\MessageRole;
use ArnaudMoncondhuy\Synapse\ReferencedFile;
use ArnaudMoncondhuy\Synapse\VoiceLine;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\Content\Audio;
use Symfony\AI\Platform\Message\Content\ContentInterface;
use Symfony\AI\Platform\Message\Content\Document;
use Symfony\AI\Platform\Message\Content\DocumentUrl;
use Symfony\AI\Platform\Message\Content\File;
use Symfony\AI\Platform\Message\Content\Image;
use Symfony\AI\Platform\Message\Content\ImageUrl;
use Symfony\AI\Platform\Message\Content\Text;
use Symfony\AI\Platform\Message\Content\Thinking;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageInterface;
use Symfony\AI\Platform\Message\ToolCallMessage;
use Symfony\AI\Platform\Message\UserMessage;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallResult;

/**
 * La forme écrite d'un message, et le message qu'elle redonne.
 *
 * Seul ce qui sert à reprendre la conversation s'écrit : le texte, les pièces jointes, les appels
 * d'outils et leurs réponses. Ce que le modèle a pensé avant de répondre ne s'écrit que devant des
 * appels d'outils, et la consigne de l'application pas du tout : elle est redonnée à chaque réponse. Une photo s'écrit
 * nettoyée de ce qu'elle dit du lieu et de l'appareil. Un fichier que l'application a déjà lu garde
 * son texte à côté de lui, et le modèle reçoit ce texte à la place du fichier. La phrase qu'une
 * réponse a écrite pour être dite se garde à part du texte que le modèle relit.
 *
 * @internal
 */
final class MessageCodec
{
    public const string REFERENCE = ConversationMessage::REFERENCE;

    public const string REFERENCE_GONE = '[Le fichier « %s » n\'est plus accessible : il a été retiré, ou la personne n\'a plus le droit de le lire.]';

    public const string REFERENCE_UNREADABLE = '[Le fichier « %s » est joint, mais son format ne se lit pas ici.]';

    public const string REFERENCE_TEXT = 'Contenu du fichier « %s » :';

    /** Le plus de caractères d'un fichier texte cité que le modèle lit. */
    public const int REFERENCE_TEXT_LENGTH = 50_000;

    /**
     * @return array{MessageRole, array<string, mixed>}|null nul pour une consigne
     */
    public static function encode(MessageInterface $message): ?array
    {
        return match (true) {
            $message instanceof UserMessage => [MessageRole::User, ['parts' => array_values(array_filter(array_map(self::part(...), $message->getContent())))]],
            $message instanceof AssistantMessage => self::assistantContent($message),
            $message instanceof ToolCallMessage => [MessageRole::Tool, [
                'call' => self::call($message->getToolCall()),
                'result' => $message->asText() ?? '',
            ] + self::produced($message)],
            default => null,
        };
    }

    /**
     * Les fichiers qu'un calcul a produits, écrits comme des pièces jointes : ils se rouvrent, et le
     * modèle qui relit le fil ne les reçoit pas. Pour une page lue, son image, et à côté les étapes, l'adresse et le titre.
     *
     * @return array{parts?: list<array<string, mixed>>, page?: array<mixed>}
     */
    private static function produced(ToolCallMessage $message): array
    {
        $files = $message->getMetadata()->get(ComputedResult::FILES);
        $parts = [];

        foreach (\is_array($files) ? $files : [] as $file) {
            if ($file instanceof File) {
                $parts[] = self::file(str_starts_with($file->getFormat(), 'image/') ? 'image' : 'file', $file, $file->asBinary());
            }
        }

        $page = $message->getMetadata()->get(ReadPage::DETAILS);

        return ([] === $parts ? [] : ['parts' => $parts]) + (\is_array($page) ? [ConversationMessage::PAGE => $page] : []);
    }

    /**
     * La phrase écrite pour être dite ne s'écrit pas : le modèle qui relit le fil ne la reprend
     * pas. Une réponse sans texte ni appel d'outil ne s'écrit pas : relue, elle serait un message vide,
     * que certains fournisseurs refusent. Ce que le modèle a pensé ne s'écrit que devant des appels
     * d'outils, où il le demande pour continuer.
     *
     * @return array{MessageRole, array<string, mixed>}|null
     */
    private static function assistantContent(AssistantMessage $message): ?array
    {
        $text = VoiceLine::removedFrom($message->asText() ?? '');
        $calls = array_map(self::call(...), $message->getToolCalls());

        if ('' === trim($text) && [] === $calls) {
            return null;
        }

        $content = ['text' => $text, 'calls' => $calls];
        $spoken = VoiceLine::of($message->asText() ?? '');

        if (null !== $spoken) {
            $content['spoken'] = $spoken;
        }

        if ([] !== $calls && $message->hasThinking()) {
            $content['thinking'] = array_map(static fn (Thinking $thinking): array => ['text' => $thinking->getContent(), 'signature' => $thinking->getSignature()], $message->getThinking());
        }

        return [MessageRole::Assistant, $content];
    }

    /**
     * @param array<string, mixed> $content
     */
    public static function decode(MessageRole $role, array $content): MessageInterface
    {
        return match ($role) {
            MessageRole::User => Message::ofUser(...array_map(self::contentOf(...), self::listOf($content['parts'] ?? []))),
            MessageRole::Assistant => self::assistant($content),
            MessageRole::Tool => Message::ofToolCall(self::callOf(self::mapOf($content['call'] ?? [])), self::text($content['result'] ?? '')),
        };
    }

    /**
     * Le texte que la personne lit dans un message, sans ses pièces jointes ni ses appels d'outils.
     *
     * @param array<string, mixed> $content
     */
    public static function readable(MessageRole $role, array $content): string
    {
        return ConversationMessage::textOf($role, $content);
    }

    /**
     * Le contenu d'un message de la personne, ses fichiers cités remplacés par ce que
     * l'application en rouvre : le fichier lui-même, son texte, ou une phrase qui dit pourquoi le
     * modèle ne le voit pas.
     *
     * @param array<string, mixed>              $content
     * @param \Closure(string): ?ReferencedFile $open
     *
     * @return array<string, mixed>
     */
    public static function withReferencesOpened(array $content, \Closure $open): array
    {
        $parts = self::listOf($content['parts'] ?? []);

        foreach ($parts as $place => $part) {
            if (self::REFERENCE !== ($part['type'] ?? null) || '' === self::text($part['reference'] ?? '')) {
                continue;
            }

            $name = self::text($part['name'] ?? '');
            $file = $open(self::text($part['reference']));
            $parts[$place] = null === $file ? ['type' => 'text', 'text' => \sprintf(self::REFERENCE_GONE, Fence::name($name))] : self::opened($file);
        }

        return ['parts' => $parts] + $content;
    }

    /**
     * @return array<string, mixed>
     */
    private static function opened(ReferencedFile $file): array
    {
        if (str_starts_with($file->format, 'image/')) {
            return ['type' => 'image', 'format' => $file->format, 'name' => $file->name, 'data' => base64_encode(ImageMetadata::strip($file->bytes, $file->format) ?? $file->bytes)];
        }

        if ('application/pdf' === $file->format) {
            return ['type' => 'document', 'format' => $file->format, 'name' => $file->name, 'data' => base64_encode($file->bytes)];
        }

        if (str_starts_with($file->format, 'text/') && mb_check_encoding($file->bytes, 'UTF-8')) {
            return ['type' => 'text', 'text' => new OutsideText(mb_substr($file->bytes, 0, self::REFERENCE_TEXT_LENGTH), \sprintf(self::REFERENCE_TEXT, Fence::name($file->name)), contacts: true)->told()];
        }

        return ['type' => 'text', 'text' => \sprintf(self::REFERENCE_UNREADABLE, Fence::name($file->name))];
    }

    /**
     * Les parties d'un message de la personne, à leur place : celle qui désigne ses pièces jointes.
     *
     * @param array<string, mixed> $content
     *
     * @return list<array<mixed>>
     */
    public static function parts(array $content): array
    {
        return self::listOf($content['parts'] ?? []);
    }

    /**
     * Les fichiers que la personne a joints à un message, dans l'ordre où elle les a mis, ou ceux
     * qu'un calcul a produits, avec leur place parmi les parties du message.
     *
     * @param array<string, mixed> $content
     *
     * @return list<array{place: int, name: string, format: string, reference: ?string, read: ?string}>
     */
    public static function attachments(MessageRole $role, array $content): array
    {
        if (MessageRole::Assistant === $role) {
            return [];
        }

        $files = [];

        foreach (self::parts($content) as $place => $part) {
            if (\in_array($part['type'] ?? null, ConversationMessage::FILES, true)) {
                $files[] = ['place' => $place, 'name' => self::text($part['name'] ?? ''), 'format' => self::text($part['format'] ?? ''), 'reference' => null, 'read' => ReadText::of($part)];
            } elseif (self::REFERENCE === ($part['type'] ?? null) && '' !== self::text($part['reference'] ?? '')) {
                $files[] = ['place' => $place, 'name' => self::text($part['name'] ?? ''), 'format' => self::text($part['format'] ?? ''), 'reference' => self::text($part['reference']), 'read' => null];
            }
        }

        return $files;
    }

    /**
     * Ce que la personne a dit dans les audios d'un message, tels que l'application les a
     * transcrits ; vide sans eux.
     *
     * @param array<string, mixed> $content
     */
    public static function heard(MessageRole $role, array $content): string
    {
        if (MessageRole::User !== $role) {
            return '';
        }

        $heard = array_filter(array_map(static fn (array $part): string => 'audio' === ($part['type'] ?? null) ? (ReadText::of($part) ?? '') : '', self::parts($content)));

        return implode("\n", $heard);
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function part(ContentInterface $part): ?array
    {
        if ($part instanceof ReadFile) {
            $file = self::part($part->file);

            return null === $file || '' === trim($part->text) ? $file : $file + ['read' => trim($part->text)];
        }

        return match (true) {
            $part instanceof Text => ['type' => 'text', 'text' => $part->getText()],
            $part instanceof CitedFile => ['type' => self::REFERENCE, 'reference' => $part->file->reference, 'name' => $part->file->name, 'format' => $part->file->format],
            $part instanceof Image => self::file('image', $part, ImageMetadata::strip($part->asBinary(), $part->getFormat()) ?? $part->asBinary()),
            $part instanceof Document => self::file('document', $part, $part->asBinary()),
            $part instanceof Audio => self::file('audio', $part, $part->asBinary()),
            $part instanceof File => self::file('file', $part, $part->asBinary()),
            $part instanceof ImageUrl => ['type' => 'image_url', 'url' => $part->getUrl()],
            $part instanceof DocumentUrl => ['type' => 'document_url', 'url' => $part->getUrl()],
            default => null,
        };
    }

    /**
     * @return array<string, mixed>
     */
    private static function file(string $type, File $file, string $bytes): array
    {
        return ['type' => $type, 'format' => $file->getFormat(), 'name' => $file->getFilename(), 'data' => base64_encode($bytes)];
    }

    /**
     * @param array<mixed> $part
     */
    private static function contentOf(array $part): ContentInterface
    {
        $data = static fn (): string => (string) base64_decode(self::text($part['data'] ?? ''), true);
        $format = self::text($part['format'] ?? 'application/octet-stream');
        $name = '' === self::text($part['name'] ?? '') ? null : self::text($part['name']);
        $read = ReadText::of($part);

        if (null !== $read && \in_array($part['type'] ?? null, ConversationMessage::FILES, true)) {
            return new Text(ReadText::told(self::text($part['type']), self::text($part['name'] ?? ''), $read));
        }

        return match ($part['type'] ?? null) {
            'image' => new Image($data(), $format, $name),
            'document' => new Document($data(), $format, $name),
            'audio' => new Audio($data(), $format, $name),
            'file' => new File($data(), $format, $name),
            'image_url' => new ImageUrl(self::text($part['url'] ?? '')),
            'document_url' => new DocumentUrl(self::text($part['url'] ?? '')),
            self::REFERENCE => '' === self::text($part['reference'] ?? '') ? new Text('') : new CitedFile(new FileReference(self::text($part['reference']), self::text($part['name'] ?? ''), $format)),
            default => new Text(self::text($part['text'] ?? '')),
        };
    }

    /**
     * @param array<string, mixed> $content
     */
    private static function assistant(array $content): AssistantMessage
    {
        $text = self::text($content['text'] ?? '');
        $calls = array_map(static fn (array $call): ToolCall => self::callOf($call), self::listOf($content['calls'] ?? []));
        $parts = array_map(static function (array $thinking): Thinking {
            $signature = $thinking['signature'] ?? null;

            return new Thinking(self::text($thinking['text'] ?? ''), \is_string($signature) ? $signature : null);
        }, self::listOf($content['thinking'] ?? []));

        if ('' !== $text) {
            $parts[] = $text;
        }

        if ([] !== $calls) {
            $parts[] = new ToolCallResult($calls);
        }

        return Message::ofAssistant(...$parts);
    }

    /**
     * @return array<string, mixed>
     */
    private static function call(ToolCall $call): array
    {
        return ['id' => $call->getId(), 'name' => $call->getName(), 'arguments' => $call->getArguments(), 'signature' => $call->getSignature()];
    }

    /**
     * @param array<mixed> $call
     */
    private static function callOf(array $call): ToolCall
    {
        $signature = $call['signature'] ?? null;

        return new ToolCall(self::text($call['id'] ?? ''), self::text($call['name'] ?? ''), self::mapOf($call['arguments'] ?? []), \is_string($signature) ? $signature : null);
    }

    private static function text(mixed $value): string
    {
        return \is_string($value) ? $value : '';
    }

    /**
     * @return list<array<mixed>>
     */
    private static function listOf(mixed $value): array
    {
        return \is_array($value) ? array_values(array_filter($value, \is_array(...))) : [];
    }

    /**
     * @return array<string, mixed>
     */
    private static function mapOf(mixed $value): array
    {
        if (!\is_array($value)) {
            return [];
        }

        $map = [];

        foreach ($value as $key => $item) {
            $map[(string) $key] = $item;
        }

        return $map;
    }
}
