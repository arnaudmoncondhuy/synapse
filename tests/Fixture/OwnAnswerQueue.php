<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Fixture;

use ArnaudMoncondhuy\Synapse\AnswerQueue;
use ArnaudMoncondhuy\Synapse\AnswerRequest;

/**
 * La file d'une application qui répond elle-même, sans le moteur : le test dit comment.
 */
final class OwnAnswerQueue implements AnswerQueue
{
    /** @var (\Closure(AnswerRequest): void)|null */
    public ?\Closure $answer = null;

    public function queue(AnswerRequest $request): void
    {
        null === $this->answer || ($this->answer)($request);
    }
}
