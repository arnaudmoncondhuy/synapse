<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Conversation;

use ArnaudMoncondhuy\Synapse\Agent\Answer;
use ArnaudMoncondhuy\Synapse\Agent\Ending;
use ArnaudMoncondhuy\Synapse\Agent\PendingGesture;
use ArnaudMoncondhuy\Synapse\CallContext;
use ArnaudMoncondhuy\Synapse\HeldAnswer;
use ArnaudMoncondhuy\Synapse\HeldAnswerStore;
use ArnaudMoncondhuy\Synapse\MessageRole;
use ArnaudMoncondhuy\Synapse\Purpose;
use ArnaudMoncondhuy\Synapse\UncleanableImage;
use Psr\Clock\ClockInterface;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\SystemMessage;
use Symfony\AI\Platform\Message\Template;

/**
 * Les réponses arrêtées sur des gestes, gardées d'une requête à l'autre : une réponse faite hors
 * d'un fil de discussion (un worker, par exemple) s'arrête en attendant l'accord de la personne,
 * et sa décision arrive plus tard, par une autre requête, qui la reprend
 * ({@see \ArnaudMoncondhuy\Synapse\Agent\Assistant::resume()}).
 *
 * Tout ce qu'il faut pour reprendre se garde : la conversation entière (consigne, appels d'outils,
 * leurs réponses et leurs signatures), la conversation telle qu'elle a été confiée, l'usage, le
 * contexte de l'appel, les capacités, les outils permis et les gestes en attente. Une réponse
 * gardée ne se reprend qu'une fois, pour son compte, et avant qu'elle expire.
 */
final readonly class HeldAnswers
{
    /** Le nombre d'heures qu'une réponse se garde, de départ. */
    public const int HOURS = 24;

    /**
     * @param class-string<Purpose>|null $purposes l'énumération des usages de l'application
     * @param int                        $hours    le nombre d'heures qu'une réponse se garde
     */
    public function __construct(
        private HeldAnswerStore $store,
        private ClockInterface $clock,
        private ?string $purposes = null,
        private int $hours = self::HOURS,
    ) {
        if ($hours < 1) {
            throw new \InvalidArgumentException('Une réponse se garde au moins une heure.');
        }
    }

    /**
     * Garde la réponse sous cette clé, pour ce compte ; une réponse déjà gardée sous la même clé est
     * remplacée.
     *
     * @throws \LogicException           pour une réponse qui n'attend l'accord de personne
     * @throws \InvalidArgumentException pour une clé vide ou trop longue
     * @throws UncleanableImage          pour une photo de la conversation qui ne se nettoie pas
     */
    public function hold(Answer $answer, string $key, ?string $account): void
    {
        if (Ending::AwaitingApproval !== $answer->ending) {
            throw new \LogicException('Cette réponse n\'attend l\'accord de personne : elle ne se garde pas.');
        }

        $now = $this->clock->now();
        $this->store->dropExpired($now);
        $this->store->hold(new HeldAnswer($key, $account, (string) $answer->purpose->value, [
            'paused' => PausedAnswer::encode($answer, 0),
            'messages' => self::encodeMessages($answer->messages),
            'asked' => self::encodeMessages($answer->asked),
            'context' => self::encodeContext($answer->context),
        ], $now, $now->modify(\sprintf('+%d hours', $this->hours))));
    }

    /**
     * Les gestes qui attendent l'accord dans la réponse gardée sous cette clé ; aucun sans elle,
     * quand elle a expiré ou qu'elle est faite pour un autre compte.
     *
     * @return list<PendingGesture>
     */
    public function pending(string $key, ?string $account): array
    {
        $held = $this->store->find($key);

        if (null === $held || !$held->belongsTo($account) || !$held->stillHeldAt($this->clock->now())) {
            return [];
        }

        return PausedAnswer::pending(self::mapOf($held->answer['paused'] ?? null));
    }

    /**
     * Prend la réponse gardée sous cette clé, prête à reprendre : elle n'est plus gardée ensuite.
     * Seul le premier appel la rend ; nul après, quand elle a expiré, qu'elle est faite pour un
     * autre compte, ou que son usage n'est plus déclaré.
     */
    public function take(string $key, ?string $account): ?Answer
    {
        $held = $this->store->take($key, $account, $this->clock->now());

        if (null === $held) {
            return null;
        }

        $purpose = $this->purposeOf($held->purpose);

        if (null === $purpose) {
            return null;
        }

        return PausedAnswer::decode(
            self::mapOf($held->answer['paused'] ?? null),
            self::decodeMessages($held->answer['messages'] ?? null),
            self::decodeMessages($held->answer['asked'] ?? null),
            $purpose,
            self::decodeContext(self::mapOf($held->answer['context'] ?? null)),
        );
    }

    /**
     * N'en garde plus rien ; sans réponse sous cette clé, ne fait rien.
     */
    public function drop(string $key): void
    {
        $this->store->drop($key);
    }

    private function purposeOf(string $value): ?Purpose
    {
        if (null === $this->purposes) {
            return null;
        }

        try {
            $purpose = $this->purposes::tryFrom($value);
        } catch (\TypeError) {
            return null;
        }

        return $purpose instanceof Purpose ? $purpose : null;
    }

    /**
     * @return list<array<string, mixed>>
     *
     * @throws UncleanableImage
     */
    private static function encodeMessages(MessageBag $messages): array
    {
        $encoded = [];

        foreach ($messages->getMessages() as $message) {
            if ($message instanceof SystemMessage) {
                $content = $message->getContent();
                $encoded[] = $content instanceof Template
                    ? ['role' => 'system', 'template' => $content->getTemplate(), 'type' => $content->getType()]
                    : ['role' => 'system', 'text' => $content];

                continue;
            }

            $written = MessageCodec::encode($message);

            if (null !== $written) {
                $encoded[] = ['role' => $written[0]->value, 'content' => $written[1]];
            }
        }

        return $encoded;
    }

    private static function decodeMessages(mixed $encoded): MessageBag
    {
        $messages = [];

        foreach (\is_array($encoded) ? $encoded : [] as $message) {
            if (!\is_array($message)) {
                continue;
            }

            if ('system' === ($message['role'] ?? null)) {
                $messages[] = isset($message['template']) && \is_string($message['template'])
                    ? Message::forSystem(new Template($message['template'], \is_string($message['type'] ?? null) ? $message['type'] : 'string'))
                    : Message::forSystem(\is_string($message['text'] ?? null) ? $message['text'] : '');

                continue;
            }

            $role = MessageRole::tryFrom(\is_string($message['role'] ?? null) ? $message['role'] : '');

            if (null !== $role) {
                $messages[] = MessageCodec::decode($role, self::mapOf($message['content'] ?? null));
            }
        }

        return new MessageBag(...$messages);
    }

    /**
     * @return array<string, mixed>
     */
    private static function encodeContext(CallContext $context): array
    {
        return [
            'account' => $context->account,
            'subject' => $context->subject,
            'run' => $context->run,
            'conversation' => $context->conversation,
            'pace' => $context->pace,
            'quick' => $context->quick,
            'model' => $context->model,
            'rehearsal' => $context->rehearsal,
            'background' => $context->background,
            'stage' => $context->stage,
            'away' => $context->away,
        ];
    }

    /**
     * @param array<string, mixed> $context
     */
    private static function decodeContext(array $context): CallContext
    {
        $text = static fn (string $field): ?string => \is_string($context[$field] ?? null) && '' !== $context[$field] ? $context[$field] : null;

        return new CallContext(
            $text('account'),
            $text('subject'),
            $text('run'),
            $text('conversation'),
            $text('pace'),
            true === ($context['quick'] ?? null),
            $text('model'),
            true === ($context['rehearsal'] ?? null),
            true === ($context['background'] ?? null),
            $text('stage'),
            true === ($context['away'] ?? null),
        );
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
