<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Demo;

/**
 * L'Atelier du Pont, un réparateur d'électroménager inventé pour la démonstration : ses
 * réparations en cours et ses rendez-vous. Tout y est fictif, et rien ne s'y écrit.
 */
final class Workshop
{
    public const string NAME = 'L\'Atelier du Pont';

    /**
     * @var array<string, array{appareil: string, client: string, ville: string, etat: string, ton: string, ouvert: string, fiche: string}>
     */
    public const array REPAIRS = [
        'R-2026-031' => [
            'appareil' => 'Lave-linge Bosch Serie 6',
            'client' => 'Mme Martin',
            'ville' => 'Gournay-en-Bray',
            'etat' => 'Pièce attendue',
            'ton' => 'warning',
            'ouvert' => '09/12/2026',
            'fiche' => "Fuite sous la porte à chaque essorage. Diagnostic : joint de hublot fendu.\nPièce commandée le 11 décembre (joint 00772659), livraison prévue le 19.\nPose à planifier dès réception, le matin de préférence : Mme Martin travaille l'après-midi.",
        ],
        'R-2026-032' => [
            'appareil' => 'Four Whirlpool AKZ9',
            'client' => 'M. Lefèvre',
            'ville' => 'Forges-les-Eaux',
            'etat' => 'Réparé, à facturer',
            'ton' => 'success',
            'ouvert' => '02/12/2026',
            'fiche' => "Le four ne chauffait plus en mode sole. Résistance inférieure remplacée le 12 décembre.\nEssai de deux heures concluant. Facture à envoyer : pièce 38 €, main-d'œuvre 1 h 30.",
        ],
        'R-2026-033' => [
            'appareil' => 'Aspirateur Dyson V11',
            'client' => 'Mme Diallo',
            'ville' => 'Neufchâtel-en-Bray',
            'etat' => 'Devis en attente',
            'ton' => 'warning',
            'ouvert' => '13/12/2026',
            'fiche' => "S'arrête après deux minutes. Batterie hors d'usage (cellules gonflées).\nDevis envoyé le 15 décembre : batterie d'origine 129 €, pose 20 €. Pas de réponse à ce jour.",
        ],
        'R-2026-034' => [
            'appareil' => 'Réfrigérateur Liebherr CNsl',
            'client' => 'Boulangerie Caron',
            'ville' => 'Gournay-en-Bray',
            'etat' => 'Diagnostic prévu',
            'ton' => 'info',
            'ouvert' => '17/12/2026',
            'fiche' => "Compresseur bruyant la nuit, température stable à 5 °C.\nDiagnostic sur place prévu le 22 décembre à 7 h, avant l'ouverture de la boutique.",
        ],
    ];

    /**
     * Les rendez-vous déjà pris, en heures de la journée qui suit le jour donné : de quoi montrer
     * des créneaux libres qui ne tombent pas toujours au même endroit.
     *
     * @return list<array{int, int, int}> jour à partir de demain, heure de début, heure de fin
     */
    public const array APPOINTMENTS = [
        [0, 9, 11],
        [0, 14, 16],
        [1, 8, 10],
        [1, 13, 17],
        [2, 10, 12],
    ];

    /**
     * @return array{appareil: string, client: string, ville: string, etat: string, ton: string, ouvert: string, fiche: string}|null
     */
    public static function repair(string $reference): ?array
    {
        return self::REPAIRS[strtoupper(trim($reference))] ?? null;
    }

    public static function card(string $reference): ?string
    {
        $repair = self::repair($reference);

        return null === $repair ? null : \sprintf("Réparation %s — %s\nClient : %s, %s. Ouverte le %s. État : %s.\n%s", strtoupper(trim($reference)), $repair['appareil'], $repair['client'], $repair['ville'], $repair['ouvert'], $repair['etat'], $repair['fiche']);
    }
}
