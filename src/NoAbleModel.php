<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Un appel ne peut pas partir : aucun modèle que les réglages lui permettent ne sait faire ce dont
 * son usage ou son envoi a besoin ({@see NeedsAbilities}). Il n'est pas parti, et ne s'est donc pas payé.
 */
final class NoAbleModel extends \RuntimeException
{
    /**
     * @param list<string> $needs ce qui manque, en mots lisibles
     */
    private function __construct(string $message, public readonly array $needs)
    {
        parent::__construct($message);
    }

    /**
     * @param list<string> $needs ce dont l'usage a besoin, en mots lisibles
     */
    public static function forPurpose(Purpose $purpose, array $needs): self
    {
        return new self(\sprintf(
            'Aucun modèle des réglages ne sait faire ce dont la tâche « %s » a besoin (%s) : en ajouter un qui le sait, ou le choisir pour cette tâche dans l\'onglet « Modèles ».',
            $purpose->value,
            implode(', ', $needs),
        ), $needs);
    }

    /**
     * @param list<string> $needs ce dont l'usage a besoin, en mots lisibles
     */
    public static function forcedModel(Purpose $purpose, string $model, array $needs): self
    {
        return new self(\sprintf(
            'Le modèle « %s », demandé pour la tâche « %s », ne sait pas faire ce dont elle a besoin (%s) : il n\'est pas remplacé, l\'appel ne part pas.',
            $model,
            $purpose->value,
            implode(', ', $needs),
        ), $needs);
    }

    /**
     * Les modèles que les réglages donnent à cette tâche ne rendent pas d'empreintes.
     */
    public static function forEmbeddings(Purpose $purpose, string $model): self
    {
        return new self(\sprintf(
            'La tâche « %s » demande des empreintes, mais « %s », le modèle que les réglages lui donnent, n\'en rend pas : choisir un modèle d\'empreintes du catalogue pour le préréglage « empreintes » ou pour cette tâche, dans l\'onglet « Modèles ».',
            $purpose->value,
            $model,
        ), ['rend des empreintes']);
    }
}
