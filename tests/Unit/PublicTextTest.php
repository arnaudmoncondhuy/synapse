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

    public function testAPrivateNameIsRecognisedWithOrWithoutItsAccents(): void
    {
        self::assertFalse(PublicText::allows('Helene Dupont pharmacie', ['Hélène']), 'nom privé accentué, texte sans accent');
        self::assertFalse(PublicText::allows('Hélène Dupont pharmacie', ['Helene']), 'nom privé sans accent, texte accentué');
        self::assertFalse(PublicText::allows('HELENE pharmacie', ['Hélène']), 'ni les accents ni la casse ne comptent');
        self::assertFalse(PublicText::allows('avis Lefevre Jerome plombier', ['Jérôme Lefèvre']), 'un nom de plusieurs mots, sans ses accents et dans le désordre');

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
}
