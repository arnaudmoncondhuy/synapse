<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Doctrine;

use ArnaudMoncondhuy\Synapse\ConversationCipher;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Ferme et rouvre ce que les tables gardent des conversations, avec le chiffreur de l'application.
 * Sans chiffreur, rien ne se ferme, et ce qui l'a été reste illisible.
 *
 * Une valeur fermée est une structure JSON à une seule clé, posée là où le paquet n'écrit que ses
 * propres structures : aucun texte écrit par une personne ne peut lui ressembler.
 *
 * @internal
 */
final class ConversationVault
{
    public const string SEALED = 'sealed';

    private bool $told = false;

    public function __construct(
        private readonly ?ConversationCipher $cipher = null,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    public function closes(): bool
    {
        return null !== $this->cipher;
    }

    /**
     * @throws \RuntimeException quand le chiffreur ne rend pas un texte chiffré : rien ne s'écrit alors en clair
     */
    public function seal(#[\SensitiveParameter] string $text, ?string $account): string
    {
        $failure = null;

        try {
            $sealed = $this->cipher?->encrypt($text, $account);
        } catch (\Throwable $thrown) {
            // Le message d'une panne du chiffreur pourrait citer le texte : seul son nom se garde.
            $sealed = null;
            $failure = $thrown::class;
        }

        if (null === $sealed || '' === $sealed || $sealed === $text || 1 !== preg_match('//u', $sealed)) {
            throw new \RuntimeException(\sprintf('Une conversation n\'a pas pu être chiffrée, et ne s\'écrit pas en clair : le chiffreur de synapse.conversation_cipher %s.', null === $failure ? 'n\'a pas rendu un texte chiffré en UTF-8' : 'a échoué ('.$failure.')'));
        }

        return $sealed;
    }

    /**
     * Le texte d'origine, ou nul quand il ne s'ouvre pas.
     */
    public function open(string $sealed, ?string $account): ?string
    {
        $failure = null === $this->cipher ? 'aucun chiffreur' : null;

        try {
            $text = $this->cipher?->decrypt($sealed, $account);
        } catch (\Throwable $thrown) {
            $text = null;
            $failure = $thrown::class;
        }

        if (null === $text && !$this->told) {
            $this->told = true;
            $this->logger->error('Une conversation chiffrée ne s\'ouvre pas : la clé a changé, ou le texte est abîmé.', ['exception' => $failure]);
        }

        return $text;
    }

    /**
     * @param array<mixed> $value
     *
     * @return array{sealed: string}
     *
     * @throws \JsonException quand la valeur ne s'écrit pas en JSON
     */
    public function sealValue(#[\SensitiveParameter] array $value, ?string $account): array
    {
        return [self::SEALED => $this->seal(json_encode($value, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_PRESERVE_ZERO_FRACTION), $account)];
    }

    /**
     * @return array<mixed>|null nul quand la valeur ne s'ouvre pas
     */
    public function openValue(mixed $value, ?string $account): ?array
    {
        $sealed = \is_array($value) ? $value[self::SEALED] ?? null : null;
        $text = \is_string($sealed) ? $this->open($sealed, $account) : null;
        $opened = null === $text ? null : json_decode($text, true);

        return \is_array($opened) ? $opened : null;
    }

    public static function isSealed(mixed $value): bool
    {
        return \is_array($value) && 1 === \count($value) && \is_string($value[self::SEALED] ?? null);
    }

    /**
     * Si la colonne d'un fil ne garde rien en clair à côté de ce qu'elle garde fermé.
     */
    public static function isSealedThread(mixed $value): bool
    {
        return \is_array($value) && 1 === \count($value) && \is_array($value[self::SEALED] ?? null);
    }
}
