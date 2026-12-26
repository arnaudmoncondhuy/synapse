<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Demo;

use ArnaudMoncondhuy\Synapse\AnswerQueue;
use ArnaudMoncondhuy\Synapse\AnswerRequest;

/**
 * La file de la démonstration, avec `DEMO_WORKER=1` : chaque réponse se fait dans un processus à
 * elle, comme dans un worker, pendant que la page suit le fil.
 */
final readonly class DemoQueue implements AnswerQueue
{
    public function __construct(
        private string $projectDir,
    ) {
    }

    public function queue(AnswerRequest $request): void
    {
        $file = (string) tempnam($this->projectDir.'/var', 'answer');
        file_put_contents($file, serialize($request));

        exec(\sprintf('php %s demo:answer %s > /dev/null 2>&1 &', escapeshellarg($this->projectDir.'/bin/console'), escapeshellarg($file)));
    }
}
