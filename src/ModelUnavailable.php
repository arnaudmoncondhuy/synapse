<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Aucun modèle du rôle n'a pu servir l'appel, pour une raison qui tient au fournisseur ou aux
 * réglages. Chaque essai est au journal ; l'erreur d'origine du dernier est la précédente.
 */
final class ModelUnavailable extends \RuntimeException
{
    /**
     * @param list<array{model: string, region: ?string, failure: ProviderFailure}> $attempts dans l'ordre où ils ont été faits
     */
    private function __construct(string $message, public readonly array $attempts, ?\Throwable $previous)
    {
        parent::__construct($message, 0, $previous);
    }

    /**
     * @param non-empty-list<array{model: string, region: ?string, failure: ProviderFailure}> $attempts
     */
    public static function after(array $attempts, ?\Throwable $previous): self
    {
        $lines = array_map(
            static fn (array $attempt): string => \sprintf('« %s » (région %s) : %s', $attempt['model'], $attempt['region'] ?? 'non dite', $attempt['failure']->describe()),
            $attempts,
        );

        $missing = $previous instanceof MissingProviderKey ? ' '.$previous->getMessage() : '';

        return new self('Aucun modèle n\'a pu répondre. '.implode(' ; ', $lines).'.'.$missing, $attempts, $previous);
    }
}
