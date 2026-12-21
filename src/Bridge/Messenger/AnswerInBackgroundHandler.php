<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Messenger;

use ArnaudMoncondhuy\Synapse\Bridge\Http\LiveAnswer;
use ArnaudMoncondhuy\Synapse\CeilingReached;
use ArnaudMoncondhuy\Synapse\Conversation\Chat;
use ArnaudMoncondhuy\Synapse\NoSettings;
use ArnaudMoncondhuy\Synapse\UncleanableImage;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Donne, dans le worker, la réponse confiée, et l'écrit dans le fil.
 *
 * Une réponse qui échoue ne se refait pas d'elle-même — un outil a pu agir avant la panne — : le
 * fil dit la phrase à montrer à la personne, qui peut la refaire d'un bouton. Le message ne lève
 * donc jamais, pour que le transport ne le rejoue pas.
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
            if (!$failure instanceof CeilingReached && !$failure instanceof NoSettings && !$failure instanceof UncleanableImage) {
                $this->logger->error('Une réponse faite en arrière-plan a échoué.', ['exception' => $failure::class, 'code' => $failure->getCode()]);
            }

            $this->chat->failed($message->request, LiveAnswer::sentence($failure));
        }
    }
}
