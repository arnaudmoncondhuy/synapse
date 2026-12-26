<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Messenger;

use ArnaudMoncondhuy\Synapse\Bridge\Http\LiveAnswer;
use ArnaudMoncondhuy\Synapse\CeilingReached;
use ArnaudMoncondhuy\Synapse\Conversation\Chat;
use ArnaudMoncondhuy\Synapse\NoSettings;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Donne, dans le worker, la réponse confiée, et l'écrit dans le fil.
 *
 * Une réponse qui échoue ne se refait pas d'elle-même — un outil a pu agir avant la panne — : le
 * fil dit la phrase à montrer à la personne, qui peut la refaire d'un bouton. Le message ne lève
 * donc jamais, pour que le transport ne le rejoue pas, même quand la phrase ne s'écrit pas : qui
 * suit le fil apprend alors que la réponse a disparu, une fois {@see Chat::GONE_AFTER} passé.
 */
final readonly class AnswerInBackgroundHandler
{
    public function __construct(
        private Chat $chat,
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    public function __invoke(AnswerInBackground $message): void
    {
        try {
            $this->chat->answerQueued($message->request);
        } catch (\Throwable $failure) {
            if (!$failure instanceof CeilingReached && !$failure instanceof NoSettings) {
                $this->logger->error('Une réponse faite en arrière-plan a échoué.', ['exception' => $failure::class, 'code' => $failure->getCode()]);
            }

            $this->tell($message, LiveAnswer::sentence($failure));
        }
    }

    private function tell(AnswerInBackground $message, string $sentence): void
    {
        try {
            $this->chat->failed($message->request, $sentence);
        } catch (\Throwable $failure) {
            $this->logger->error('L\'échec d\'une réponse faite en arrière-plan n\'a pas pu s\'écrire dans son fil.', ['exception' => $failure::class, 'code' => $failure->getCode()]);
        }
    }
}
