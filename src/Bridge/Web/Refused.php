<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Web;

/**
 * Le refus d'une requête de l'API, avec son code HTTP et la phrase à montrer telle quelle.
 *
 * @internal
 */
final class Refused extends \RuntimeException
{
    public const string NOT_FOUND = 'Introuvable : ce fil, ou ce sujet, n\'existe pas ici pour vous.';

    public function __construct(public readonly int $status, string $message = self::NOT_FOUND)
    {
        parent::__construct($message);
    }
}
