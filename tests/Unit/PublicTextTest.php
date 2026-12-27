<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit;

use ArnaudMoncondhuy\Synapse\PublicText;
use PHPUnit\Framework\TestCase;

/**
 * Ce qui peut partir vers un moteur de recherche : des mots publics seulement.
 */
final class PublicTextTest extends TestCase
{
    public function testNothingPrivateLeavesInAWebSearch(): void
    {
        $private = ['Anne', 'Jean Dupont'];

        foreach ([
            'secret' => 'tarif box mot de passe : Lilas2024!',
            'adresse' => 'horaires piscine 12 rue Victor Hugo',
            'adresse avec bis' => 'déchetterie 3 bis, avenue Foch',
            'rue sans numéro' => 'boulangerie rue des Lilas',
            'plaque' => 'contrôle technique AB-123-CD',
            'date complète' => 'horoscope né le 12/03/1984',
            'courriel' => 'contact anne.martin@exemple.fr',
            'lien' => 'avis https://exemple.fr/page',
            'adresse web' => 'promo www.exemple.fr',
            'code postal' => 'mairie 76440',
            'téléphone' => 'qui appelle 06 12 34 56 78',
            'prénom' => 'cadeau anniversaire pour Anne',
            'nom complet, dans le désordre' => 'avis Dupont Jean plombier',
            'vide' => '   ',
        ] as $case => $text) {
            self::assertFalse(PublicText::allows($text, $private), $case);
        }

        foreach ([
            'tarif électricité heures creuses 2026',
            'horaires déchetterie Forges-les-Eaux',
            'meilleure box internet fibre',
            'Jean-Paul Sartre biographie',
        ] as $text) {
            self::assertTrue(PublicText::allows($text, $private), $text);
        }

        self::assertTrue(PublicText::allows('cadeau anniversaire pour Jean'), 'une partie seulement d\'un nom privé ne le désigne pas');
        self::assertFalse(PublicText::allows('cadeau anniversaire pour Jean', ['Jean']), 'un nom donné par l\'application le désigne');
    }

    public function testAPageOpensUnlessItsAddressCarriesASecretAMailOrThePersonsName(): void
    {
        $private = ['Jean Dupont', 'Anne'];

        foreach ([
            'https://exemple.fr/suivi?client=dupont+jean',
            'https://exemple.fr/profil/%41nne',
            'https://exemple.fr/?mail=paul%40exemple.fr',
            'https://exemple.fr/?api_key=sk-ant-api03-0123456789abcdefghijklmnopqrstuvwxyzABCDEFGH',
        ] as $address) {
            self::assertFalse(PublicText::allowsAddress($address, $private), $address);
        }

        foreach ([
            'https://exemple.fr/seance/salle_gen_csalle=P0757.html',
            'https://exemple.fr/actu/2026/12/27/article-6123456789.html',
            'https://exemple.fr/magasins/76440-forges/12-rue-de-la-republique',
        ] as $address) {
            self::assertTrue(PublicText::allowsAddress($address, $private), $address);
        }

        self::assertTrue(PublicText::allowsAddress('https://exemple.fr/profil/anne'), 'quand les réglages laissent partir les mots privés');
    }

    public function testAStreetNamedByItsLooksAndABirthDateInWordsStayOutOfAWebSearch(): void
    {
        foreach ([
            'plombier 12 Grande Rue', 'plombier 3 bis, vieille route', 'livraison 7 petite rue Neuve', 'livraison 4 Grand-Rue',
            'livraison 12B Grande Rue', 'livraison 12 quater Gde Rue', 'livraison 12 ancien chemin', 'livraison 12 bas chemin', 'livraison 12 grand bd', 'livraison 12 petite résidence', "livraison 12 alle\u{301}e Verte",
            'horoscope né le 12 mars 1985', 'personne né(e) le 12 mars', 'horoscope née le 1er août 1990', 'NÉ LE 12 MARS 1985', 'âge si né en mars 1985',
            'né·e le 12 mars 1985', 'né.e le 12 mars 1985', 'née à Lyon le 12 mars 1985', 'né le jeudi 12 mars 1985', 'né le 12 déc. 1985', "né le\n12 mars 1985", 'née à St. Malo le 12 mars 1985', 'née à la maternité du Belvédère de Mont-Saint-Aignan le 12 mars 1985', 'né le 12-mars-1985', 'née le 1 er août 1990', 'né le 12 juill. 1985', 'ne le 12 mars 1985',
            "ne\u{301} le 12 mars 1985", "né le 12 ma\u{200B}rs 1985", 'date de naissance : 12 mars 1985', 'date de naissance (12 mars 1985)',
            'ma date de naissance est le 12 mars 1985', 'date de naissance : mars 1985', 'naissance le 3 décembre',
        ] as $text) {
            self::assertFalse(PublicText::allows($text), $text);
        }

        foreach ([
            'météo du 26 décembre 2026', 'marché de Noël 12 grandes villes', 'route du Rhum classement', 'feuille de route', 'quel chanteur est né en Normandie',
            '3 petites routes à vélo', 'cadeau de naissance', 'prime de naissance 2027', 'prime de naissance janvier 2027', 'congé de naissance applicable au 1er janvier 2027', 'congé de naissance en juillet 2026',
            'agneaux nés en mars', 'vent NE mars 2026', '2026 Grande Place Bruxelles', '2026 nouveau cours de cuisine', 'ne ferme pas le 12 mars',
        ] as $text) {
            self::assertTrue(PublicText::allows($text), $text);
        }
    }

    public function testWhenPrivateWordsMayLeaveANameAStreetOrADatePassesButNeverASecretAMailALinkNorAPhone(): void
    {
        foreach ([
            'cadeau anniversaire pour Anne Martin',
            'horaires piscine 12 rue Victor Hugo 76440 Forges-les-Eaux',
            'concert Rouen 30/12/2026', 'concert Rouen le 30.12.2026 à 20h30', 'concert Rouen 2026-12-30 18h', 'concert Rouen 2026-12-30 18:30',
            'calendrier scolaire 2026-2027', 'horoscope né le 12 mars 1985', 'contrôle technique AB-123-CD',
        ] as $text) {
            self::assertTrue(PublicText::allowsPrivateWords($text), $text);
        }

        foreach ([
            'secret' => 'tarif box mot de passe : Lilas2024!',
            'courriel' => 'contact anne.martin@exemple.fr',
            'lien' => 'avis https://exemple.fr/page',
            'adresse web' => 'promo www.exemple.fr',
            'téléphone' => 'qui appelle 06 12 34 56 78',
            'téléphone collé' => 'qui appelle 0612345678',
            'téléphone international' => 'qui appelle +33 6 12 34 56 78',
            'téléphone aux tirets longs' => 'qui appelle 06–12–34–56–78',
            'huit chiffres' => 'qui appelle 12 34 56 78',
            'téléphone après une date' => 'concert 30/12/2026 06 12 34 56 78',
            'chiffres collés à une date' => 'qui appelle 06 2026-12-30',
            'chiffres après une date' => 'qui appelle 30.12.2026 06 12',
            'vide' => '   ',
            'illisible' => "horaires \xE9t\xE9",
        ] as $case => $text) {
            self::assertFalse(PublicText::allowsPrivateWords($text), $case);
        }
    }

    public function testWhenPrivateWordsMayLeaveAPhoneStaysOutWhateverItsSeparatorsButDatesTimesAndPricesLeave(): void
    {
        foreach ([
            '0475/123456', '0475 / 123 456', '02/1234567', '061/234567', '030/123456', '0612 / 345678', '6/12/34/56/78', '06/12/10/11/12',
            '(555) 123-4567', '06:12:34:56:78', '06 12:34 56 78', '0475–123456', '612 345 678', '33 612 345 678', '+33 612 345 678', '02/123456', '04/12/34/56',
            '30/12/2026 0475/123456', '13:30 0475/123456', '+2026-2027',
        ] as $phone) {
            self::assertFalse(PublicText::allowsPrivateWords('qui appelle du '.$phone), $phone);
        }

        foreach ([
            'séances 13:30 16:10 19:00', 'séances 9:00 13:30 16:10 19:00', 'train 3131 13:30 16:10', 'séances 13h30 16h10 19h', 'piscine ouverte 08:30 - 12:00 / 14:00 - 18:00',
            'hôtel du 30/12/2026 - 02/01/2027', 'hôtel 30-12-2026 - 02-01-2027', 'hôtel (30/12/2026) 2 personnes', 'concert 30/12/2026 18:30 - 20:00', 'location 09/2026 - 06/2027',
            'calendrier scolaire 2026 – 2027', 'voiture entre 10 000 - 15 000 euros', 'salaire 2 000 / 2 500 / 3 000 euros', 'dalles de 30, 40, 50, 60 cm', 'décalage UTC+1 08:30 - 12:00',
            'client 123456 avis', 'porte 4821', 'avis exemple.fr',
        ] as $text) {
            self::assertTrue(PublicText::allowsPrivateWords($text), $text);
        }
    }

    public function testAPrivateNameIsRecognisedWithOrWithoutItsAccents(): void
    {
        self::assertFalse(PublicText::allows('Helene Dupont pharmacie', ['Hélène']), 'nom privé accentué, texte sans accent');
        self::assertFalse(PublicText::allows('Hélène Dupont pharmacie', ['Helene']), 'nom privé sans accent, texte accentué');
        self::assertFalse(PublicText::allows('HELENE pharmacie', ['Hélène']), 'ni les accents ni la casse ne comptent');
        self::assertFalse(PublicText::allows('avis Lefevre Jerome plombier', ['Jérôme Lefèvre']), 'un nom de plusieurs mots, sans ses accents et dans le désordre');

        self::assertFalse(PublicText::allows("He\u{301}le\u{300}ne Dupont pharmacie", ['Hélène']), 'des accents écrits à part de leur lettre');
        self::assertFalse(PublicText::allows('Hélène Dupont pharmacie', ["He\u{301}le\u{300}ne"]), 'des accents à part dans le nom privé');
        self::assertFalse(PublicText::allows("Hé\u{200B}lène Dupont pharmacie", ['Hélène']), 'un signe invisible au milieu du nom');

        self::assertFalse(PublicText::allows("pharmacie\u{200B}Hélène Dupont", ['Hélène']), 'un signe invisible qui colle le nom à un autre mot');

        foreach (['Łukasz' => 'Lukasz', 'Němcová' => 'Nemcova', 'Trần' => 'Tran', 'Ionuț' => 'Ionut', 'Đorđević' => 'Dordevic', 'Işık' => 'Isik'] as $name => $plain) {
            self::assertFalse(PublicText::allows($plain.' pharmacie', [$name]), $name);
            self::assertFalse(PublicText::allows($name.' pharmacie', [$plain]), $plain);
        }

        self::assertTrue(PublicText::allows('pharmacie de garde ce soir', ['Hélène']), 'un mot sans rapport passe toujours');
    }

    public function testAFoundTextThatWouldMakeSomeoneCallWriteOrGoSomewhereIsToldApart(): void
    {
        self::assertTrue(PublicText::asksToContact('Appelez le 02 35 90 12 34'));
        self::assertTrue(PublicText::asksToContact('Écrivez à contact@exemple.fr'));
        self::assertTrue(PublicText::asksToContact('Voir exemple.com'));
        self::assertFalse(PublicText::asksToContact('Le tarif baisse de 5 % en février.'));

        self::assertTrue(PublicText::disguisedContact('06/12/34/56/78'));
        self::assertTrue(PublicText::disguisedContact('exemple point fr'));
        self::assertTrue(PublicText::disguisedContact('anne (at) exemple'));
        self::assertTrue(PublicText::disguisedContact('anne arobase exemple'));
        self::assertFalse(PublicText::disguisedContact('Rendez-vous mardi à 14 h.'));
    }

    public function testADateOrAPeriodOfTwoYearsIsNotANumberToCall(): void
    {
        foreach ([
            'Votre attestation 2026-2027 est arrivée.',
            'Votre attestation (2026-2027) est arrivée.',
            'À rendre avant le 2026-12-30.',
            'À rendre le 30.12.2026',
            '30-12-2026 : dernier jour',
            'Du 2026-12-30 au 2027-01-05, puis du 01.02.2027 au 28.02.2027',
            'Le contrat 1999-2000, signé le 1999-01-31',
            'Départ 2026-12-30T14:30',
        ] as $text) {
            self::assertFalse(PublicText::asksToContact($text), $text);
            self::assertFalse(PublicText::disguisedContact($text), $text);
        }
    }

    public function testANumberStaysANumberEvenWhenADateTouchesItOrLooksLikeIt(): void
    {
        foreach ([
            'huit chiffres' => 'Appelez le 12 34 56 78',
            'huit chiffres collés' => 'Appelez le 12345678',
            'neuf chiffres' => 'Appelez le 612-345-678',
            'dix chiffres' => 'Appelez le 0612345678',
            'dix chiffres et des points' => 'Appelez le 06.12.34.56.78',
            'plus de dix chiffres' => 'Appelez le +33 6 12 34 56 78',
            'un numéro après une date' => 'Le 2026-12-30, appelez le 06 12 34 56 78',
            'un numéro avant une période' => 'Appelez le 06 12 34 56 78 pour 2026-2027',
            'des chiffres avant une date' => 'Appelez le 06 2026-12-30',
            'des chiffres avant une date, un point' => 'Appelez le 06.20.12.2026',
            'des chiffres avant une date, une espace insécable' => "Appelez le 06\u{A0}20.12.2026",
            'des chiffres avant une date, plusieurs espaces' => 'Appelez le 06     2026-12-30',
            'des chiffres avant une date, une parenthèse' => 'Appelez le 06 (2026-12-30)',
            'des chiffres avant une date, à la ligne' => "Appelez le 06\n2026-12-30",
            'des chiffres après une date' => 'Appelez le 20-12-2026 06',
            'des chiffres après une période' => 'Appelez le 2026-2027-06',
            'un indicatif' => 'Appelez le +2026-2027',
            'deux dates qui se touchent' => 'Appelez le 2026-12-30 2027-01-05',
            'une date sans séparateur' => 'Appelez le 20261230',
            'une date aux séparateurs mêlés' => 'Appelez le 30.12-2026',
            'deux années séparées par une espace' => 'Appelez le 2026 2027',
            'un mois impossible' => 'Appelez le 2026-13-30',
            'un jour impossible' => 'Appelez le 32.12.2026',
            'une année trop loin' => 'Appelez le 30-12-2126',
            'une période hors des années' => 'Appelez le 2026-3027',
            'un courriel' => 'Avant le 2026-12-30, écrivez à contact@exemple.fr',
            'un courriel fait d\'une période' => 'Écrivez à 2026-2027@exemple.fr',
            'un lien' => 'Voir https://exemple.fr/2026-2027',
            'une adresse web faite d\'une période' => 'Voir 2026-2027.fr',
        ] as $case => $text) {
            self::assertTrue(PublicText::asksToContact($text), $case);
            self::assertTrue(PublicText::disguisedContact($text), $case);
        }

        self::assertTrue(PublicText::disguisedContact('Appelez le 06/12/34/56/78 avant le 2026-12-30'));
        self::assertTrue(PublicText::disguisedContact('Pour 2026-2027, voir exemple point fr'));
    }

    public function testADateStillStaysOutOfAWebSearch(): void
    {
        self::assertFalse(PublicText::allows('horoscope né le 1984-03-12'));
        self::assertFalse(PublicText::allows('horoscope né le 12.03.1984'));
        self::assertFalse(PublicText::allows('calendrier scolaire 2026-2027 né le 1984-03-12'));
    }

    public function testAPeriodOfTwoYearsMayLeaveInAWebSearchUnlessOtherDigitsTouchIt(): void
    {
        foreach ([
            'calendrier scolaire 2026-2027',
            'calendrier scolaire (2026-2027) zone B',
            'barème 2025-2026, puis 2026-2027',
        ] as $text) {
            self::assertTrue(PublicText::allows($text), $text);
        }

        foreach ([
            'des chiffres avant' => 'qui appelle 06 2026-2027',
            'des chiffres après' => 'qui appelle 2026-2027-06',
            'des chiffres après une parenthèse' => 'qui appelle (2026-2027) 06',
            'un indicatif' => 'qui appelle +2026-2027',
            'une espace au lieu du tiret' => 'qui appelle 2026 2027',
            'hors des années' => 'qui appelle 2026-3027',
            'une référence qui recule' => 'facture 2026-2014',
            'une date de naissance sans séparateur' => 'né le 2012-1985',
            'un numéro ailleurs' => 'calendrier 2026-2027 mairie 02 35 90 12 34',
            'un code postal ailleurs' => 'calendrier 2026-2027 mairie 76440',
            'un courriel' => 'avis 2026-2027@exemple.fr',
            'un lien' => 'avis https://exemple.fr/2026-2027',
        ] as $case => $text) {
            self::assertFalse(PublicText::allows($text), $case);
        }

        self::assertFalse(PublicText::allows('calendrier 2026-2027 pour Anne', ['Anne']), 'un nom privé bloque toujours');
    }

    public function testAPhoneNumberStaysOutOfAWebSearchWhateverStandsBetweenItsDigits(): void
    {
        foreach ([
            'qui appelle du 06 - 12 - 34 - 56 - 78',
            'qui appelle du 06–12–34–56–78',
            'qui appelle du 06,12,34,56,78',
            'qui appelle du 06, 12, 34, 56, 78',
            'qui appelle du 06·12·34·56·78',
            'qui appelle du 06  12  34  56  78',
            "qui appelle du 06\n12\n34\n56\n78",
            'qui appelle du +33 6 – 12 – 34 – 56 – 78',
            'qui appelle du +33 (0)6 - 12 - 34 - 56 - 78',
            'qui appelle du 0033 6 - 12 - 34 - 56 - 78',
            'qui appelle du 0612 – 34 – 56 – 78',
            'qui appelle du 0475/12 34 56',
            'qui appelle du 02/123 45 67',
        ] as $text) {
            self::assertFalse(PublicText::allows($text), $text);
        }

        foreach ([
            'piscine ouverte 08:30 - 12:00 / 14:00 - 18:00',
            'voiture entre 10 000 - 15 000 euros',
            'location du 09/2026 - 06/2027',
            'calendrier scolaire 2026 – 2027',
            'dalles de 30, 40, 50, 60 cm',
            'villes de 10 000, 20 000, 50 000 habitants',
            'salaire 2 000 / 2 500 / 3 000 euros',
            'loyer +10 % 2026-2027',
            'décalage UTC+1 08:30 - 12:00',
            'lave-linge 8 kg'.str_repeat(' ', 3000).'avis',
        ] as $text) {
            self::assertTrue(PublicText::allows($text), $text);
        }
    }

    public function testALongTextIsReadInAMomentWhateverItRepeats(): void
    {
        $start = microtime(true);

        foreach (['date de naissance'.str_repeat(' ', 50_000), 'date de naissance'.str_repeat("\n", 50_000), 'né'.str_repeat(' ', 50_000), str_repeat('né le 12 ', 5_000), str_repeat('12 grande ', 5_000), str_repeat('12:30 ', 10_000), str_repeat('2026-12-30 - ', 5_000), str_repeat('10 000 - ', 8_000), str_repeat('1', 50_000), '12'.str_repeat(' ', 50_000)] as $text) {
            PublicText::allows($text.'fin');
            PublicText::allowsPrivateWords($text.'fin');
        }

        self::assertLessThan(3.0, microtime(true) - $start);
    }

    public function testATextTheFilterCannotReadNeverLeavesInAWebSearch(): void
    {
        self::assertFalse(PublicText::allows("horaires de la piscine \xE9t\xE9"), 'un octet mal encodé');
        self::assertFalse(PublicText::allows(str_repeat('12.5 ', 20_000).'appeler le 06 12 34 56 78'), 'une suite démesurée');
        self::assertTrue(PublicText::asksToContact("Appelez \xE9"), 'il ne se montre pas non plus au nom de l\'assistant');
        self::assertTrue(PublicText::disguisedContact("Appelez \xE9"));
    }
}
