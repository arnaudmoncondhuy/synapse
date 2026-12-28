<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Conversation;

use ArnaudMoncondhuy\Synapse\CallContext;
use ArnaudMoncondhuy\Synapse\Conversation;
use ArnaudMoncondhuy\Synapse\ConversationMessage;
use ArnaudMoncondhuy\Synapse\Conversations;
use ArnaudMoncondhuy\Synapse\MessageRole;
use ArnaudMoncondhuy\Synapse\Origin;
use ArnaudMoncondhuy\Synapse\Origins;
use ArnaudMoncondhuy\Synapse\TitleSource;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Les fils qui attendent leur titre : une réponse les y inscrit, et ils se nomment une fois qu'elle
 * est partie vers la personne. Un titre choisi ne se remplace jamais.
 */
final class ThreadTitles implements ResetInterface
{
    /** @var array<string, Origin|null> le travail qui a donné la réponse, par fil */
    private array $due = [];

    public function __construct(
        private readonly Conversations $conversations,
        private readonly Titler $titler,
        private readonly Origins $origins = new Origins(),
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * Une réponse vient de s'écrire dans ce fil. Passé ses premiers échanges, il garde son titre.
     *
     * @param list<ConversationMessage> $messages ceux que la réponse a relus
     */
    public function answered(Conversation $conversation, array $messages): void
    {
        if (TitleSource::Chosen !== $conversation->titleSource && null === $conversation->summary && self::exchanges($messages) <= Titler::EXCHANGES) {
            $this->due[$conversation->id] = $this->origins->current();
        }
    }

    /**
     * Nomme les fils inscrits. Un titre qui ne peut pas s'écrire laisse celui d'avant.
     */
    public function flush(): void
    {
        $due = $this->due;
        $this->due = [];

        foreach ($due as $id => $origin) {
            // L'appel garde le nom du travail qui a donné la réponse, même refermé depuis.
            $entered = null !== $origin && $this->origins->enter($origin->name, $origin->case, $origin->parent, true);

            try {
                $conversation = $this->conversations->find($id);

                if (null !== $conversation) {
                    $this->write($conversation);
                }
            } catch (\Throwable $failure) {
                $this->logger->warning('Le titre d\'un fil n\'a pas pu s\'écrire : il garde celui d\'avant.', ['exception' => $failure::class]);
            } finally {
                if ($entered) {
                    $this->origins->leave();
                }
            }
        }
    }

    /**
     * Nomme ce fil tout de suite, d'après ses premiers échanges, sauf si son titre est choisi.
     *
     * @return Conversation le fil tel qu'il est ensuite
     *
     * @throws \Throwable ce qui a empêché l'appel
     */
    public function write(Conversation $conversation): Conversation
    {
        $messages = null === $conversation->trashedAt && TitleSource::Chosen !== $conversation->titleSource ? $this->conversations->messages($conversation->id, 0, false) : [];

        if (0 === self::exchanges($messages) || !self::replaceable($conversation, $messages)) {
            return $conversation;
        }

        $title = $this->titler->title($messages, TitleSource::Model === $conversation->titleSource ? $conversation->title : null, new CallContext($conversation->account, $conversation->subject, null, $conversation->id));

        if (null === $title) {
            return $conversation;
        }

        return $this->conversations->locked($conversation->id, function () use ($conversation, $title): Conversation {
            $current = $this->conversations->find($conversation->id);

            // Renommé ou effacé pendant que le modèle écrivait : ce titre arrive trop tard.
            if (null === $current || $current->title !== $conversation->title || $current->titleSource !== $conversation->titleSource) {
                return $current ?? $conversation;
            }

            $titled = $current->titled($title, TitleSource::Model);
            $this->conversations->update($titled);

            return $titled;
        });
    }

    public function reset(): void
    {
        $this->due = [];
    }

    /**
     * Si le titre peut céder la place. Celui dont le fil ne dit pas d'où il vient compte comme choisi,
     * à moins qu'il ne soit vide ou le début du premier message. Un titre chiffré qui ne s'ouvre pas
     * se garde : la clé peut revenir.
     *
     * @param list<ConversationMessage> $messages
     */
    private static function replaceable(Conversation $conversation, array $messages): bool
    {
        if (Conversation::UNREADABLE_TITLE === $conversation->title) {
            return false;
        }

        return null !== $conversation->titleSource
            ? TitleSource::Chosen !== $conversation->titleSource
            : '' === $conversation->title || (isset($messages[0]) && $conversation->title === Title::of($messages[0]->role, $messages[0]->content));
    }

    /**
     * @param list<ConversationMessage> $messages
     */
    private static function exchanges(array $messages): int
    {
        return \count(array_filter($messages, static fn (ConversationMessage $message): bool => MessageRole::User === $message->role));
    }
}
