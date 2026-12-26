<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Gateway;

use ArnaudMoncondhuy\Synapse\MissingProviderKey;
use ArnaudMoncondhuy\Synapse\ProviderFailure;
use Symfony\AI\Platform\Exception\AuthenticationException;
use Symfony\AI\Platform\Exception\BadRequestException;
use Symfony\AI\Platform\Exception\ModelNotFoundException;
use Symfony\AI\Platform\Exception\RateLimitExceededException;
use Symfony\AI\Platform\Exception\RuntimeException;
use Symfony\AI\Platform\Exception\ServerException;
use Symfony\Contracts\HttpClient\Exception\HttpExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TimeoutExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

/**
 * Lit dans une erreur si le fournisseur, ou l'accès qu'on lui demande, en est la cause.
 *
 * Seuls la classe de l'erreur et le code HTTP qu'elle porte sont lus : rien de ce que le
 * fournisseur a écrit. Une erreur qui tient à l'appel lui-même (demande mal formée, contenu
 * refusé, contexte trop long) n'en est pas une.
 *
 * @internal
 */
final class FailureReading
{
    private const array REFUSED = [400, 413, 415, 422];

    public static function of(\Throwable $error): ?ProviderFailure
    {
        return match (true) {
            $error instanceof MissingProviderKey => ProviderFailure::Denied,
            $error instanceof ModelNotFoundException => ProviderFailure::NotFound,
            $error instanceof RateLimitExceededException => ProviderFailure::RateLimited,
            $error instanceof ServerException => ProviderFailure::Unavailable,
            $error instanceof AuthenticationException => ProviderFailure::Denied,
            $error instanceof TransportExceptionInterface => ProviderFailure::Unreachable,
            $error instanceof HttpExceptionInterface => self::ofStatus($error->getResponse()->getStatusCode()),
            $error instanceof RuntimeException && 1 === preg_match('/^API Error \[(authentication|permission)_error\]/', $error->getMessage()) => ProviderFailure::Denied,
            $error instanceof RuntimeException => self::ofStatus(self::statusOf($error)),
            default => null,
        };
    }

    /**
     * Si l'appel est parti avant d'être coupé : le délai d'attente de la réponse est dépassé, ce
     * que dit le client HTTP, et non le fournisseur. Une connexion qui n'a pas abouti n'a rien
     * envoyé.
     */
    public static function cutAfterSending(\Throwable $error): bool
    {
        for ($cause = $error; null !== $cause; $cause = $cause->getPrevious()) {
            if ($cause instanceof TimeoutExceptionInterface
                || ($cause instanceof TransportExceptionInterface && 1 === preg_match('/^(Idle timeout reached|Max duration was reached|Operation timed out)/', $cause->getMessage()))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Si le fournisseur a refusé la demande elle-même : un fichier ou un réglage qu'il ne prend pas.
     */
    public static function refusesRequest(\Throwable $error): bool
    {
        return $error instanceof BadRequestException
            || ($error instanceof HttpExceptionInterface && \in_array($error->getResponse()->getStatusCode(), self::REFUSED, true))
            || ($error instanceof RuntimeException && (\in_array(self::statusOf($error), self::REFUSED, true) || str_starts_with($error->getMessage(), 'API Error [invalid_request_error]')));
    }

    private static function ofStatus(int $status): ?ProviderFailure
    {
        return match (true) {
            401 === $status, 403 === $status => ProviderFailure::Denied,
            404 === $status => ProviderFailure::NotFound,
            429 === $status => ProviderFailure::RateLimited,
            $status >= 500 && $status <= 599 => ProviderFailure::Unavailable,
            default => null,
        };
    }

    /**
     * Le code HTTP d'une erreur de plateforme : son code quand il en est un, ou celui que son
     * message annonce (« response code 404 »).
     */
    private static function statusOf(RuntimeException $error): int
    {
        $code = (int) $error->getCode();

        if ($code >= 400 && $code <= 599) {
            return $code;
        }

        return 1 === preg_match('/response code (\d{3})/', $error->getMessage(), $match) ? (int) $match[1] : 0;
    }
}
