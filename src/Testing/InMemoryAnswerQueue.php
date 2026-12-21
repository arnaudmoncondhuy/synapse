<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Testing;

use ArnaudMoncondhuy\Synapse\AnswerQueue;
use ArnaudMoncondhuy\Synapse\AnswerRequest;

/**
 * Les réponses confiées, gardées en mémoire, pour les tests d'une application : le test les
 * reprend une à une et les fait donner.
 */
final class InMemoryAnswerQueue implements AnswerQueue
{
    /** @var list<AnswerRequest> */
    private array $requests = [];

    public function queue(AnswerRequest $request): void
    {
        $this->requests[] = $request;
    }

    /**
     * La plus ancienne réponse confiée, retirée de la file ; nulle quand la file est vide.
     */
    public function take(): ?AnswerRequest
    {
        return array_shift($this->requests);
    }

    /**
     * @return list<AnswerRequest>
     */
    public function waiting(): array
    {
        return $this->requests;
    }
}
