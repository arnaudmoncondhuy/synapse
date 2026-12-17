<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Fixture;

use Google\Auth\FetchAuthTokenInterface;

/**
 * Un compte de service qui délivre ses jetons dans l'ordre donné.
 */
final class ScriptedCredentials implements FetchAuthTokenInterface
{
    public int $fetched = 0;

    /**
     * @param list<array<string, int|string>> $tokens
     */
    public function __construct(private array $tokens)
    {
    }

    /**
     * @return array<string, int|string>
     */
    public function fetchAuthToken(?callable $httpHandler = null): array
    {
        ++$this->fetched;

        return array_shift($this->tokens) ?? throw new \LogicException('Plus aucun jeton à délivrer.');
    }

    public function getCacheKey(): string
    {
        return 'essai';
    }

    public function getLastReceivedToken(): ?array
    {
        return null;
    }
}
