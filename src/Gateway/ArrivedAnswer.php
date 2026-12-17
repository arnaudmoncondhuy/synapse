<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Gateway;

/**
 * Enveloppe l'erreur d'une réponse arrivée chez nous, déjà comptée : aucun repli ne la refait.
 *
 * @internal
 */
final class ArrivedAnswer extends \RuntimeException
{
    public function __construct(\Throwable $error)
    {
        parent::__construct($error->getMessage(), 0, $error);
    }
}
