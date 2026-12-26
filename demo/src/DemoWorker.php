<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Demo;

use ArnaudMoncondhuy\Synapse\AnswerRequest;
use ArnaudMoncondhuy\Synapse\Bridge\Messenger\AnswerInBackground;
use ArnaudMoncondhuy\Synapse\Bridge\Messenger\AnswerInBackgroundHandler;
use ArnaudMoncondhuy\Synapse\Conversation\Chat;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;

/**
 * Donne une réponse que la file de la démonstration a confiée.
 */
#[AsCommand('demo:answer', 'Donne une réponse confiée par la page.', hidden: true)]
final readonly class DemoWorker
{
    public function __construct(
        private Chat $chat,
    ) {
    }

    public function __invoke(#[Argument('Le fichier qui porte la demande.')] string $file): int
    {
        $request = unserialize((string) file_get_contents($file));
        unlink($file);

        if (!$request instanceof AnswerRequest) {
            return Command::FAILURE;
        }

        new AnswerInBackgroundHandler($this->chat)(new AnswerInBackground($request));

        return Command::SUCCESS;
    }
}
