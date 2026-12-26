<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Un plafond de dépense est atteint : cet appel n'est pas parti, et ne s'est donc pas payé. Un appel
 * parti avant lui pour la même demande, coupé avant sa réponse, reste compté.
 */
final class CeilingReached extends \RuntimeException
{
    /** Vrai pour une limite qui passe avant la fin du jour : les demandes d'une heure, ou celles en cours. */
    public private(set) bool $hourly = false;

    public static function daily(Money $spent, Money $ceiling): self
    {
        return new self(\sprintf(
            'Le plafond du jour est atteint : %.2f %s dépensés pour %.2f %s permis.',
            $spent->amount(),
            $spent->currency->value,
            $ceiling->amount(),
            $ceiling->currency->value,
        ));
    }

    public static function reserved(Money $spent, Money $open, Money $reserve): self
    {
        return new self(\sprintf(
            'Le plafond du jour est atteint hors de sa réserve : %.2f %s dépensés pour %.2f %s permis, les %.2f %s restants étant gardés pour les usages qui y ont droit.',
            $spent->amount(),
            $spent->currency->value,
            $open->amount(),
            $open->currency->value,
            $reserve->amount(),
            $reserve->currency->value,
        ));
    }

    public static function personRate(int $limit): self
    {
        $refusal = new self(\sprintf('Vous avez fait %d demandes à l\'assistant dans l\'heure, le plus que permettent les réglages. Réessayez un peu plus tard.', $limit));
        $refusal->hourly = true;

        return $refusal;
    }

    public static function atOnce(int $limit): self
    {
        $refusal = new self(\sprintf('Vous avez déjà %d demandes à l\'assistant en cours, le plus possible à la fois. Réessayez dans un instant.', $limit));
        $refusal->hourly = true;

        return $refusal;
    }

    public static function account(Money $spent, Money $ceiling): self
    {
        return new self(\sprintf(
            'Le plafond du jour de cette personne est atteint : %.2f %s dépensés pour %.2f %s permis.',
            $spent->amount(),
            $spent->currency->value,
            $ceiling->amount(),
            $ceiling->currency->value,
        ));
    }

    public static function accountMonthly(Money $spent, Money $ceiling): self
    {
        return new self(\sprintf(
            'Le plafond du mois de cette personne est atteint : %.2f %s dépensés pour %.2f %s permis.',
            $spent->amount(),
            $spent->currency->value,
            $ceiling->amount(),
            $ceiling->currency->value,
        ));
    }

    public static function accountFor(Purpose $purpose, Money $spent, Money $ceiling): self
    {
        return new self(\sprintf(
            'Le plafond du jour de l\'usage « %s » pour cette personne est atteint : %.2f %s dépensés pour %.2f %s permis.',
            $purpose->value,
            $spent->amount(),
            $spent->currency->value,
            $ceiling->amount(),
            $ceiling->currency->value,
        ));
    }

    /**
     * Le plafond du jour d'un usage, ou de la personne pour cet usage, est atteint hors de la part
     * qu'il garde à d'autres appels du même usage (les recherches, quand la mémoire se range).
     */
    public static function keptFor(Purpose $purpose, Money $spent, Money $ceiling, Money $kept, bool $person = false): self
    {
        return new self(\sprintf(
            'Le plafond du jour de l\'usage « %s »%s est atteint hors de la part gardée : %.2f %s dépensés pour %.2f %s permis, les %.2f %s restants étant gardés pour d\'autres appels de cet usage.',
            $purpose->value,
            $person ? ' pour cette personne' : '',
            $spent->amount(),
            $spent->currency->value,
            max(0, $ceiling->micros - $kept->micros) / 1_000_000,
            $ceiling->currency->value,
            $kept->amount(),
            $kept->currency->value,
        ));
    }

    public static function dailyFor(Purpose $purpose, Money $spent, Money $ceiling): self
    {
        return new self(\sprintf(
            'Le plafond du jour de l\'usage « %s » est atteint : %.2f %s dépensés pour %.2f %s permis.',
            $purpose->value,
            $spent->amount(),
            $spent->currency->value,
            $ceiling->amount(),
            $ceiling->currency->value,
        ));
    }
}
