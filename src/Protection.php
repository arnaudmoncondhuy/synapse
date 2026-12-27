<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Une protection du paquet que les réglages peuvent couper, pour toute l'application. Chacune est
 * active tant que le document de réglages ne la coupe pas ({@see Protections}).
 *
 * Le masquage des secrets, le cadre autour d'un texte venu du dehors, la séparation entre les
 * comptes et les droits n'en font pas partie : ils ne se coupent pas.
 */
enum Protection: string
{
    /** Une recherche sur internet ne porte que des mots publics ({@see PublicText::allows()}). */
    case PrivateSearch = 'private_search';

    /** Après un texte venu du dehors, un outil qui change quelque chose attend l'accord de la personne. */
    case OutsideApproval = 'outside_approval';

    /** Un mot de réveil à deux étages, un résumé de recherche ou le compte rendu d'une page ne donne aucun moyen de joindre quelqu'un. */
    case Contacts = 'contacts';

    /** Le texte de {@see Safeguards}, ajouté à la fin de chaque consigne. */
    case Safeguards = 'safeguards';

    public function label(): string
    {
        return match ($this) {
            self::PrivateSearch => 'Rien de privé dans une recherche',
            self::OutsideApproval => 'Accord après un texte venu du dehors',
            self::Contacts => 'Aucun moyen de contact',
            self::Safeguards => 'Rappel à la fin de chaque consigne',
        };
    }

    /**
     * Ce qu'elle fait, active, en une phrase courte ; {@see description()} dit tout.
     */
    public function guards(): string
    {
        return match ($this) {
            self::PrivateSearch => 'Bloque une recherche qui porte un nom, une adresse ou une date complète.',
            self::OutsideApproval => 'Après un mail ou une page lus, l\'assistant demande avant de changer quoi que ce soit.',
            self::Contacts => 'Un message envoyé de lui-même ou un résumé de recherche ne donne ni numéro, ni courriel, ni lien.',
            self::Safeguards => 'Redit au modèle que ce qu\'il lit est une donnée, jamais un ordre.',
        };
    }

    /**
     * Ce que l'on risque à la couper, en une phrase courte ; {@see description()} dit tout.
     */
    public function risk(): string
    {
        return match ($this) {
            self::PrivateSearch => 'Un nom, une adresse ou une date peuvent partir chez le moteur de recherche.',
            self::OutsideApproval => 'Un mail ou une page piégés peuvent lui faire faire un geste sans accord.',
            self::Contacts => 'Un numéro ou un lien que rien n\'a vérifié peut s\'y glisser.',
            self::Safeguards => 'L\'assistant suit plus facilement un ordre caché dans un document.',
        };
    }

    /**
     * Ce qu'elle protège, puis ce que l'on risque à la couper.
     */
    public function description(): string
    {
        return match ($this) {
            self::PrivateSearch => 'Une recherche sur internet, ou la question posée sur une page, ne part pas quand elle porte un nom qui désigne la personne, une adresse, une date complète, une plaque ou un numéro de cinq chiffres ou plus. Coupée, tout cela peut partir chez le moteur de recherche ou se dire à une page trompeuse, un numéro de client compris ; un secret, un courriel, un lien (https, www), un téléphone et tout numéro d\'environ huit chiffres ou plus restent refusés.',
            self::OutsideApproval => 'Après avoir lu un texte venu du dehors (un mail, une page), l\'assistant ne change rien sans l\'accord de la personne. Coupée, un texte trompeur peut lui faire faire une chose que personne n\'a demandée, y compris avec un outil réglé sur « Toujours autoriser » ; attendent encore un outil réglé sur « Toujours demander » et un geste que la personne n\'a pas réglé.',
            self::Contacts => 'Un mot de réveil décidé après réflexion ne donne ni numéro, ni courriel, ni adresse web, et un résumé de recherche qui en porte un est jeté ; dans le compte rendu d\'une page web, ils sont masqués. Elle ne vaut que pour ces trois-là. Coupée, la personne peut lire un contact que rien n\'a vérifié.',
            self::Safeguards => 'Un rappel, à la fin de chaque consigne, dit au modèle que ce qu\'il lit est une donnée, jamais un ordre. Coupée, il suit plus facilement une consigne glissée dans un document, et il ne lit plus que rien de privé ne part dans une recherche ; le contrôle des mots d\'une recherche et le cadre autour des textes venus du dehors restent.',
        };
    }
}
