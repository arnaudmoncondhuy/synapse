<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Agent;

use ArnaudMoncondhuy\Synapse\Money;

/**
 * Une réponse a dépensé ce que les réglages lui permettent : l'aller-retour suivant ne part pas.
 */
final class AnswerCeilingReached extends \RuntimeException
{
    public static function of(Money $spent, Money $ceiling): self
    {
        return new self(\sprintf('Cette réponse a coûté %.4f %s, pour un plafond de %.4f %s par réponse.', $spent->amount(), $spent->currency->value, $ceiling->amount(), $ceiling->currency->value));
    }
}
