<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Gateway;

use Symfony\AI\Platform\Exception\RateLimitExceededException;
use Symfony\AI\Platform\Result\DeferredResult;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Combien de secondes un fournisseur demande d'attendre quand son quota est atteint.
 *
 * L'erreur de Symfony AI le dit pour certains fournisseurs ; pour les autres, il se lit dans la
 * réponse : l'en-tête `retry-after` (des secondes ou une date), ou le `retryDelay` de Google. Seul
 * ce nombre est lu, rien de ce que le fournisseur a écrit d'autre.
 *
 * @internal
 */
final class AskedWait
{
    public static function of(\Throwable $failure, ?DeferredResult $deferred, \DateTimeImmutable $now): ?float
    {
        if (!$failure instanceof RateLimitExceededException) {
            return null;
        }

        if (null !== $failure->getRetryAfter()) {
            return max(0.0, (float) $failure->getRetryAfter());
        }

        $response = $deferred?->getRawResult()->getObject();

        return $response instanceof ResponseInterface ? self::in($response, $now) : null;
    }

    public static function in(ResponseInterface $response, \DateTimeImmutable $now): ?float
    {
        try {
            $header = trim($response->getHeaders(false)['retry-after'][0] ?? '');

            if (is_numeric($header)) {
                return max(0.0, (float) $header);
            }

            if ('' !== $header && false !== $until = strtotime($header)) {
                return max(0.0, (float) ($until - $now->getTimestamp()));
            }

            return self::delayIn($response->toArray(false));
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param array<mixed> $body
     */
    private static function delayIn(array $body): ?float
    {
        $error = $body['error'] ?? $body[0]['error'] ?? null;
        $details = \is_array($error) && \is_array($error['details'] ?? null) ? $error['details'] : [];

        foreach ($details as $detail) {
            $delay = \is_array($detail) ? $detail['retryDelay'] ?? null : null;

            if (\is_string($delay) && 1 === preg_match('/^(\d+(?:\.\d+)?)s$/', $delay, $found)) {
                return (float) $found[1];
            }
        }

        return null;
    }
}
