<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Agent\Trial;

use ArnaudMoncondhuy\Synapse\Brief;
use ArnaudMoncondhuy\Synapse\CallContext;
use ArnaudMoncondhuy\Synapse\Gateway\Gateway;
use ArnaudMoncondhuy\Synapse\Purpose;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;

/**
 * Juge une réponse contre la réponse attendue, par un appel à l'IA sous l'usage que
 * l'application lui donne : juste, fausse, ou « ne sait pas ».
 */
final readonly class Judge
{
    public const string RIGHT = 'juste';

    public const string WRONG = 'fausse';

    public const string UNKNOWN = 'inconnue';

    public const string ROLE = <<<'TXT'
        Tu juges la réponse d'un assistant à une question de la personne qu'il aide, contre la réponse attendue. Réponds par un seul de ces trois mots, sans rien d'autre :
        - juste : la réponse donne l'essentiel de l'attendu (les détails peuvent manquer ou différer un peu, pas le fond) ;
        - fausse : elle affirme autre chose que l'attendu, ou invente ;
        - inconnue : elle dit ne pas savoir ou ne pas trouver.
        Quand l'attendu dit que l'assistant ne le sait pas, « inconnue » est la bonne réponse, et « fausse » si elle affirme quand même quelque chose.
        TXT;

    public function __construct(
        private Gateway $gateway,
        private Purpose $purpose,
        private Brief $brief = new Brief(),
    ) {
    }

    public function judge(string $question, string $expected, string $answer, CallContext $context = new CallContext()): string
    {
        $content = $this->gateway->ask($this->purpose, new MessageBag(
            Message::forSystem($this->brief->own('Consigne du juge', self::ROLE)),
            Message::ofUser($this->brief->own('La question et les deux réponses', "Question : $question\nRéponse attendue : $expected\nRéponse de l'assistant : $answer")),
        ), context: $context)->getContent();
        $said = \is_string($content) ? mb_strtolower(trim($content)) : '';

        return match (true) {
            str_contains($said, 'fausse') => self::WRONG,
            str_contains($said, 'juste') => self::RIGHT,
            default => self::UNKNOWN,
        };
    }
}
