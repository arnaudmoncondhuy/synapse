<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Conversation;

use ArnaudMoncondhuy\Synapse\Brief;
use ArnaudMoncondhuy\Synapse\CallContext;
use ArnaudMoncondhuy\Synapse\ConversationMessage;
use ArnaudMoncondhuy\Synapse\Fence;
use ArnaudMoncondhuy\Synapse\Gateway\Gateway;
use ArnaudMoncondhuy\Synapse\MessageRole;
use ArnaudMoncondhuy\Synapse\Purpose;
use ArnaudMoncondhuy\Synapse\SecretMask;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;

/**
 * Tient le résumé d'un fil : le résumé précédent, augmenté des messages qui sortent de
 * l'historique gardé tel quel.
 */
final readonly class Summarizer
{
    public const string INSTRUCTION = <<<'TXT'
        Tu tiens le résumé d'une conversation entre une personne et l'assistant qui l'aide. Ce résumé remplace les messages qu'on te montre : l'assistant ne les reverra plus, il n'aura que ton résumé et les messages qui suivent. Garde tout ce qui peut encore servir, et rien d'autre.
        TXT;

    public const string RULES = <<<'TXT'
        Écris le résumé à jour. Il reprend le résumé précédent s'il y en a un et y ajoute ce que ces messages apportent ; ce qu'un message corrige remplace ce qui était dit avant. Quatre rubriques, dans cet ordre, en puces courtes :
        Décidé : ce que la personne a choisi, validé ou refusé.
        Fait : ce qui a été fait, par l'assistant ou par la personne, d'après ce qui a été dit.
        Promis : ce que l'un ou l'autre s'est engagé à faire, avec l'échéance si elle a été dite.
        En suspens : les questions restées sans réponse, ce qui attend une information ou un accord.
        Recopie à l'identique les identifiants, les noms, les montants et les dates. Écris chaque date en entier, jour, mois et année : « demain » ou « lundi » ne voudront plus rien dire. N'ajoute rien qui ne soit ni dans ces messages ni dans le résumé précédent. Une rubrique vide s'écrit « Rien ». Au plus 600 mots, sans introduction ni conclusion.
        TXT;

    public const string OUTSIDE = 'un texte venu du dehors, non recopié.';

    /** Ce qu'on garde, au plus, de la réponse d'un outil. */
    private const int TOOL_EXCERPT = 500;

    public function __construct(
        private Gateway $gateway,
        private Purpose $purpose,
        private LoggerInterface $logger = new NullLogger(),
        private Brief $brief = new Brief(),
    ) {
    }

    /**
     * Le résumé à jour, ou nul quand il n'a pas pu se faire : les messages anciens tombent alors.
     *
     * @param list<ConversationMessage> $messages
     */
    public function summarize(?string $previous, array $messages, CallContext $context): ?string
    {
        $parts = [];

        if (null !== $previous && '' !== trim($previous)) {
            $parts[] = $this->brief->own('Le résumé tenu jusqu\'ici', "Le résumé tenu jusqu'ici :\n\n".trim($previous));
        }

        $parts[] = $this->brief->own('Les messages à résumer', "Les messages à y ajouter, du plus ancien au plus récent :\n\n".implode("\n\n", array_filter(array_map(self::line(...), $messages))), \count($messages));
        $parts[] = $this->brief->own('Les règles du résumé', self::RULES);

        try {
            $result = $this->gateway->ask($this->purpose, new MessageBag(Message::forSystem($this->brief->own('Consigne du résumé', self::INSTRUCTION)), Message::ofUser(implode("\n\n", $parts))), [], $context);
        } catch (\Throwable $failure) {
            $this->logger->warning('Le résumé d\'un fil n\'a pas pu se faire : ses messages anciens ne sont plus montrés au modèle.', ['exception' => $failure::class]);

            return null;
        }

        $content = $result->getContent();
        $summary = \is_string($content) ? trim($content) : '';

        return '' === $summary ? null : $summary;
    }

    private static function line(ConversationMessage $message): string
    {
        $text = trim(MessageCodec::readable($message->role, $message->content));

        return match ($message->role) {
            MessageRole::User => 'La personne : '.Fence::without($text, self::OUTSIDE),
            MessageRole::Assistant => '' === $text ? '' : 'L\'assistant : '.$text,
            MessageRole::Tool => \sprintf('Outil « %s » : %s', self::toolName($message), self::excerpt(\is_string($message->content['result'] ?? null) ? $message->content['result'] : '')),
        };
    }

    /**
     * Le début de la réponse d'un outil. Un texte venu du dehors ne se recopie pas : le résumé part
     * ensuite dans la consigne, où rien ne l'encadrerait.
     */
    private static function excerpt(string $result): string
    {
        return Fence::framed($result) ? self::OUTSIDE : SecretMask::cut($result, self::TOOL_EXCERPT);
    }

    private static function toolName(ConversationMessage $message): string
    {
        $call = $message->content['call'] ?? null;

        return \is_array($call) && \is_string($call['name'] ?? null) ? $call['name'] : '?';
    }
}
