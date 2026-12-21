<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Memory;

/**
 * Les bornes d'une relecture : un texte piégé dans ce qu'elle a lu ne bouleverse pas tout d'un
 * coup. Des réglages de départ.
 *
 * Les faits de la personne que l'assistant réécrit ou réunit se comptent en plus par jour, comme un
 * geste borné ({@see PERSON_CHANGES}, dans `ceilings.gestures`) : sans limite déclarée, seule la
 * borne d'une relecture les tient.
 */
final readonly class RevisionBounds
{
    /** Le nom du geste qui compte les faits de la personne réécrits ou réunis. */
    public const string PERSON_CHANGES = 'facts_person_changes';

    /**
     * @param int $retained les faits neufs, au plus
     * @param int $changes  les faits revus, retirés ou partis dans une réunion, au plus
     * @param int $merged   les faits réunis en un seul, au plus
     */
    public function __construct(
        public int $retained = 5,
        public int $changes = 5,
        public int $merged = 5,
    ) {
        if ($retained < 0 || $changes < 0 || $merged < 2) {
            throw new \InvalidArgumentException('Les bornes d\'une relecture sont positives, et une réunion réunit deux faits au moins.');
        }
    }
}
