<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit;

use ArnaudMoncondhuy\Synapse\SecretMask;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Ce que le repérage des secrets cache, et ce qu'il laisse : un faux secret coûte peu (l'IA lit
 * « ••• » à sa place), un secret manqué part en clair.
 */
final class SecretMaskTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function hidden(): iterable
    {
        yield 'mot de passe annoncé' => ['mot de passe netflix : soleil', 'mot de passe netflix : •••'];
        yield 'mdp collé' => ['mdp:Tr0ub4dor', 'mdp:•••'];
        yield 'mot de passe, deux-points collé' => ['mot de passe: Soleil2024', 'mot de passe: •••'];
        yield 'clé wifi, deux-points collé' => ['clé wifi: abcdefgh', 'clé wifi: •••'];
        yield 'mot de passe, valeur collée' => ['mot de passe:Soleil2024', 'mot de passe:•••'];
        yield 'mdp sans séparateur, valeur avec chiffres' => ['mdp gmail soleil76', 'mdp gmail •••'];
        yield 'identifiant e-mail puis mot de passe' => ['mdp gmail : prenom@exemple.fr / Soleil76', 'mdp gmail : prenom@exemple.fr / •••'];
        yield 'code du portail' => ['le code du portail est 4512B', 'le code du portail est •••'];
        yield 'code wifi' => ['code wifi maison : Tr0ub4dor!42', 'code wifi maison : •••'];
        yield 'clé wifi' => ['clé wifi : abcdefgh', 'clé wifi : •••'];
        yield 'digicode' => ['Digicode 1987A pour entrer', 'Digicode ••• pour entrer'];
        yield 'code PIN' => ['code PIN de la carte SIM 1234', 'code PIN de la carte SIM •••'];
        yield 'c\'est' => ["le mot de passe de la box c'est wifimaison", "le mot de passe de la box c'est •••"];
        yield 'sur deux lignes' => ["Code alarme\n7788", "Code alarme\n•••"];
        yield 'carte bancaire' => ['carte 4970 1012 3456 7893 exp 12/28', 'carte ••• exp 12/28'];
        yield 'IBAN' => ['virer sur FR76 3000 6000 0112 3456 7890 189 demain', 'virer sur ••• demain'];
        yield 'mot de passe seul, en forme de mot de passe' => ['netflix Tr0ub4dor!42', 'netflix •••'];
        yield 'lien à jeton' => ['Clique : https://exemple.fr/reset?id=4&token=abcdefghijklmnopqrst&x=1 vite', 'Clique : https://exemple.fr/reset?id=4&token=•••&x=1 vite'];
        yield 'lien signé' => ['https://stock.exemple/f.pdf?X-Amz-Signature=0123456789abcdef0123', 'https://stock.exemple/f.pdf?X-Amz-Signature=•••'];
        yield 'en-tête d\'accès' => ['Authorization: Bearer abcdefghijklmnopqrstuv', 'Authorization: Bearer •••'];
        yield 'jeton signé' => ['(eyJhbGciOi.eyJzdWIiOi.c2lnbmF0dXJl)', '(•••)'];
        yield 'clé d\'hébergeur' => ['voir AKIA'.str_repeat('A1', 8).' ici', 'voir ••• ici'];
        yield 'clé tirée au hasard' => ['clé api sk-ant-api03-a8F3kL9mQ2xR7tY1', 'clé api •••'];
    }

    #[DataProvider('hidden')]
    public function testASecretIsHidden(string $text, string $expected): void
    {
        self::assertSame($expected, SecretMask::hide($text));
        self::assertTrue(SecretMask::contains($text));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function kept(): iterable
    {
        yield 'note ordinaire' => ['acheter du pain et rappeler à 18h'];
        yield 'lien de partage ordinaire' => ['https://docs.exemple.fr/d/1aBcDeFgHiJkLmNoPqRsTuVwXyZ/edit?tab=t.0'];
        yield 'le mot « bearer » dans une phrase' => ['the bearer responsibilities are listed'];
        yield 'code postal' => ['envoyer le colis, code postal 76270'];
        yield 'code de la route' => ['réviser le code de la route avant le 12/01'];
        yield 'mot de passe à changer, sans valeur' => ['changer le mot de passe de la box demain 14h'];
        yield 'fin de phrase après l\'annonce' => ['penser au mot de passe. Appeler Paul'];
        yield 'téléphone' => ['rappeler le garage au 02 35 12 34 56'];
        yield 'nom de produit' => ['commander un iPhone15 pour Léa'];
        yield 'adresse web' => ['lire https://exemple.fr/Article?id=42&Page=3'];
        yield 'numéro qui ne passe pas le contrôle' => ['commande 1234 5678 9012 3456'];
        yield 'heure après l\'annonce' => ['code de la porte à demander, rendez-vous 9h30'];
        yield 'où est le code' => ['Le code est dans le tiroir de l\'entrée'];
        yield 'numéro SIRET' => ['SIRET 732 829 320 00074 pour la facture'];
        yield 'adresse web sans http' => ['voir exemple.fr/Dossier/Page2 ce soir'];
    }

    #[DataProvider('kept')]
    public function testATextWithoutSecretIsLeftAsItIs(string $text): void
    {
        self::assertSame($text, SecretMask::hide($text));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function ordinaryTables(): iterable
    {
        yield 'une seule ligne' => ['2026-10-03;Pièces;7;27,42'];
        yield 'ventes' => ["date;rayon;quantité;prix unitaire\n2026-10-03;Pièces;7;27,42\n2026-10-04;Vélos;1;612,00\n2026-10-05;Accessoires;2;19,04"];
        yield 'deux colonnes' => ["rayon;total\nPièces;1687,59\nVélos;12841,52"];
        yield 'relevé bancaire' => ["Date;Libellé;Débit;Crédit;Solde\r\n03/10/2026;CARTE 02/10 BOULANGERIE DU PONT;12,40;;1 834,22\r\n05/10/2026;VIR SEPA Salaire Octobre;;2 145,00;3 979,22\r\n07/10/2026;PRLV Assurance Auto n°48213;61,30;;3 917,92"];
        yield 'export d\'appels' => ["date;heure;numéro;durée;sens\n2026-10-03;08:42;0235123456;00:03:12;entrant\n2026-10-03;09:10;+33235123457;00:00:45;Sortant"];
        yield 'inventaire' => ["Référence;Désignation;Stock;Prix HT\nV430;Vis inox 4x30;250;0,12\nP700;Pneu Route 25;14;24,90\niP15;iPhone 15 Pro;2;1 199,00"];
        yield 'mesures, mois et instants' => ["Mois;Relevé;Poids;Prix\noct-2026;2026-10-03T08:42:00;Lot 12,500kg;1200,50EUR\nnov-2026;2026-11-03T08:42:00Z;Lot 9,250kg;980,00€\ndéc.-2026;2026-12-03T08:42:00;Lot 10x15cm;n°48213"];
        yield 'demandes d\'aide' => ["date;panne;client;suivi\n2026-10-03;Mot de passe oublié;Paul;fait\n2026-10-04;Écran noir;Léa;fait\n2026-10-05;Clé cassée;Zoé;2 jours"];
        yield 'clé qui est un outil' => ["Outil;Rayon;Stock\nClé plate;Atelier;oui\nTournevis;Atelier;oui\nPompe;Vélos;12"];
        yield 'codes d\'article' => ["Désignation;Code article;Quantité\nÉcrou M8;A1042;120\nRondelle M8;A1043;300"];
        yield 'codes postaux' => ["Nom;Code postal;Ville\nDupont;76270;Neufchâtel\nMartin;76000;Rouen"];
        yield 'barres verticales' => ["|Rayon|Total|\n|---|---|\n|Pièces|1687,59|\n|Vélos|12841,52|"];
        yield 'cellule entre guillemets' => ["Nom;Ville;Note\n\"Martin;Fils\";\"Neufchâtel\";12\nDupont;Rouen;15,5\nDurand;Dieppe;9"];
        yield 'tabulations' => ["date\trayon\tprix\n2026-10-03\tPièces\t27,42"];
    }

    #[DataProvider('ordinaryTables')]
    public function testAnOrdinaryTableIsReadCellByCellAndLeftAsItIs(string $table): void
    {
        self::assertSame($table, SecretMask::hide($table));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function tablesWithSecrets(): iterable
    {
        yield 'mot de passe dans une cellule' => ["site;login;remarque\nNetflix;paul;Tr0ub4dor!42\nGaz;leo;Soleil76\nEau;eva;à jour", "site;login;remarque\nNetflix;paul;•••\nGaz;leo;•••\nEau;eva;à jour"];
        yield 'clé dans une cellule' => ["service;note;actif\nCourrier;sk-ant-api03-a8F3kL9mQ2xR7tY1;1\nCarte;aucune;0", "service;note;actif\nCourrier;•••;1\nCarte;aucune;0"];
        yield 'colonne qui nomme un secret' => ["site;identifiant;mot de passe\nNetflix;paul;soleil\nBanque;marie;\"Tr0ub;4dor\"\nGaz;leo;", "site;identifiant;mot de passe\nNetflix;paul;•••\nBanque;marie;\"•••\"\nGaz;leo;"];
        yield 'colonne de clés' => ["service;api_key;actif\nMailer;a8F3kL9mQ2;1\nCarte;b7g2;0", "service;api_key;actif\nMailer;•••;1\nCarte;•••;0"];
        yield 'colonne de codes, barres verticales' => ["lieu|code|note\nPortail|4512B|ok\nCave|7788|ok", "lieu|code|note\nPortail|•••|ok\nCave|•••|ok"];
        yield 'secret nommé par la cellule d\'à côté' => ["objet;valeur;lieu\nDigicode;1987A;Entrée\nClé wifi;abcd1234;Salon\nAlarme;coupée;Garage", "objet;valeur;lieu\nDigicode;•••;Entrée\nClé wifi;•••;Salon\nAlarme;coupée;Garage"];
        yield 'secret annoncé dans la cellule même' => ["site;remarque;suivi\nNetflix;mdp soleil76;fait\nBanque;le code est 4512B;fait\nGaz;wifi Soleil76;fait", "site;remarque;suivi\nNetflix;mdp •••;fait\nBanque;le code est •••\nGaz;wifi •••;fait"];
        yield 'point-virgule dans un mot de passe entre guillemets' => ["Netflix;Paul;\"Tr0ub4;dorX9\"\nGaz;Leo;rien\nEau;Eva;rien", "Netflix;Paul;\"•••\"\nGaz;Leo;rien\nEau;Eva;rien"];
        yield 'compte bancaire et carte' => ["nom;iban;carte\nDupont;FR76 3000 6000 0112 3456 7890 189;4970 1012 3456 7893\nMartin;aucun;aucune", "nom;iban;carte\nDupont;•••;•••\nMartin;aucun;aucune"];
        yield 'mots de passe faibles, sans en-tête' => ["Netflix;paul;soleil76\nGaz;leo;azerty99!\nEau;eva;SOLEIL76!!\nBox;zoé;aB3!xYz\nÉcole;léo;Soleil!", "Netflix;paul;•••\nGaz;leo;•••\nEau;eva;•••\nBox;zoé;•••\nÉcole;léo;Soleil!"];
        yield 'en-tête qui nomme aussi un client' => ["site;login;Mot de passe client\nNetflix;paul;7788\nGaz;leo;abricot", "site;login;Mot de passe client\nNetflix;paul;•••\nGaz;leo;•••"];
        yield 'en-tête qui nomme aussi un compte' => ["site;login;Mot de passe compte\nNetflix;paul;7788\nGaz;leo;abricot", "site;login;Mot de passe compte\nNetflix;paul;•••\nGaz;leo;•••"];
        yield 'en-tête sous un titre' => ["Mes comptes;;\nsite;login;mot de passe\nNetflix;paul;7788\nGaz;leo;abricot", "Mes comptes;;\nsite;login;mot de passe\nNetflix;paul;•••\nGaz;leo;•••"];
        yield 'en-tête sous un titre qui nomme un secret' => ["Codes des portes;;\nlieu;code;note\nPortail;4512B;ok\nCave;7788;ok", "Codes des portes;;\nlieu;code;note\nPortail;•••;ok\nCave;•••;ok"];
        yield 'titre qui nomme un secret, sans colonne qui le dise' => ["Codes des portes;;\nlieu;valeur;note\nPortail;4512B;ok\nCave;7788;ok\nJardin;libre;ok", "Codes des portes;;\nlieu;valeur;note\n•••\n•••\nJardin;libre;ok"];
        yield 'phrase qui nomme un secret avant le tableau' => ["Voici mes codes :\n\nPortail;4512B;ok\nCave;7788;ok\nJardin;libre;ok", "Voici mes codes :\n\n•••\n•••\nJardin;libre;ok"];
        yield 'en-tête de plus de quatre mots' => ["site;login;mot de passe de la boîte aux lettres\nNetflix;paul;7788\nGaz;leo;abricot", "site;login;mot de passe de la boîte aux lettres\nNetflix;paul;•••\nGaz;leo;•••"];
        yield 'en-tête où une autre colonne porte une année' => ["site;code;depuis 2026\nPortail;7788;oui\nCave;4512B;oui", "site;code;•••\nPortail;•••;oui\nCave;•••;oui"];
        yield 'en-tête derrière une marque invisible' => ["\u{FEFF}code;lieu;note\n4512B;Portail;ok\n7788;Cave;ok", "\u{FEFF}code;lieu;note\n•••;Portail;ok\n•••;Cave;ok"];
        yield 'ligne vide juste après l\'en-tête' => ["site;login;mot de passe\n\nEau;eva;7788\nEdf;ana;4512C\nBox;tom;9911", "site;login;mot de passe\n\nEau;eva;•••\nEdf;ana;•••\nBox;tom;•••"];
        yield 'lignes vides au milieu du tableau' => ["site;login;mot de passe\nEau;eva;7788\nEdf;ana;abricot\n\n\nBox;tom;9911\nGaz;leo;cerise", "site;login;mot de passe\nEau;eva;•••\nEdf;ana;•••\n\n\nBox;tom;•••\nGaz;leo;•••"];
        yield 'deux colonnes, lignes vides partout' => ["site;code\n\nEau;7788\n\nEdf;abricot", "site;code\n\nEau;•••\n\nEdf;•••"];
        yield 'cellules entre apostrophes' => ["'site';'login';'mot de passe'\n'Netflix';'paul';'7788'\n'Gaz';'leo';'ab;cd'", "'site';'login';'mot de passe'\n'Netflix';'paul';'•••'\n'Gaz';'leo';'•••'"];
        yield 'ligne découpée autrement au milieu' => ["site;code;note\nPortail;4512B;ok\nCave;7788;voir Paul ; vite\nJardin;9911;ok\nTotal;3\nGarage;5566;ok", "site;code;note\nPortail;•••;ok\n••• Paul ; vite\nJardin;•••;ok\nTotal;3\nGarage;•••;ok"];
        yield 'note sur plusieurs lignes' => ["site;code;note\nPortail;4512B;\"voir\n\navec Paul\"\nCave;7788;ok\nJardin;9911;ok", "site;code;note\nPortail;•••;\"voir\n\navec Paul\"\nCave;•••;ok\nJardin;•••;ok"];
        yield 'valeur en lettres à côté de son nom' => ["objet;valeur;lieu\nDigicode;ABCD;2e étage\nCave;libre;oui\nAlarme;coupée;Garage", "objet;valeur;lieu\nDigicode;•••;2e étage\nCave;libre;oui\nAlarme;coupée;Garage"];
        yield 'mot de passe annoncé qui porte des points-virgules' => ['mot de passe : Tr0ub;4dor;X9', 'mot de passe : •••'];
        yield 'mot de passe annoncé en lettres et points-virgules' => ['mot de passe de la box : "ab;cd;ef"', 'mot de passe de la box : "•••"'];
        yield 'mot de passe à points-virgules, sans annonce ni tableau' => ['netflix Ab3;xY9;k7Q', 'netflix •••'];
    }

    #[TestWith(['Clé Wi-Fi'])]
    #[TestWith(['WiFi'])]
    #[TestWith(['Clé secrète'])]
    #[TestWith(['API key'])]
    #[TestWith(['Client secret'])]
    #[TestWith(['Jeton'])]
    #[TestWith(['Passe'])]
    public function testAColumnIsHiddenHoweverItsHeaderNamesTheSecret(string $header): void
    {
        self::assertSame("lieu;{$header};étage\nEau;•••;2\nBox;•••;3", SecretMask::hide("lieu;{$header};étage\nEau;abricot;2\nBox;7788;3"));
    }

    #[DataProvider('tablesWithSecrets')]
    public function testASecretInACellOfATableStaysHidden(string $table, string $expected): void
    {
        self::assertSame($expected, SecretMask::hide($table));
        self::assertSame($expected, SecretMask::hide($expected), 'cacher deux fois ne change rien');
    }

    public function testAPasswordDrawnAtRandomStaysHiddenWhereverATablePutsIt(): void
    {
        $draw = new Randomizer(new Mt19937(7));
        $signs = 'abcdefghijkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789!#$%&*+=?@^_~;|-';
        $word = static fn (): string => ['soleil', 'Azerty', 'MAISON', 'licorne'][$draw->getInt(0, 3)];
        // Ce qu'un tableau cache où que ce soit, puis ce qu'il ne cache qu'annoncé.
        $strong = [
            static fn (): string => 'aB3!'.$draw->getBytesFromString($signs, $draw->getInt(6, 14)),
            static fn (): string => 'aB3!'.$draw->getBytesFromString('abcXYZ789', 3),
            static fn (): string => $word().$draw->getInt(10, 9999),
            static fn (): string => $word().$draw->getInt(1, 99).['!', '!!', '$', '@'][$draw->getInt(0, 3)],
        ];
        $weak = [
            static fn (): string => (string) $draw->getInt(1000, 999999),
            static fn (): string => $draw->getInt(1000, 9999).'B',
            static fn (): string => $word().'bleu',
        ];
        $anywhere = ["Netflix;Paul;%s\nGaz;Leo;%s\nEau;Eva;%s", "2026-10-03;Netflix;%s;Paul\n2026-10-04;Gaz;%s;Leo\n2026-10-05;Eau;%s;Eva", "site;note;suivi\nNetflix;avec %s;Vu 2\nGaz;%s;Vu 3\nEau;rien;Vu 4", '2026-10-03;Netflix;%s;12,50'];
        $announced = ["site;login;mot de passe\nNetflix;Paul;%s\nGaz;Leo;%s", "Mes comptes;;\nsite;code client;Mot de passe client\nNetflix;Paul;%s\nTotal;2\nGaz;Leo;%s", "\u{FEFF}mot de passe;site\n%s;Netflix\n%s;Gaz", "objet;valeur;étage\nDigicode;%s;2E\nClé wifi;%s;3E\nAlarme;coupée;4E", "Mes codes\nPortail;%s;2e\nCave;%s;3e\nJardin;libre;4e", 'mot de passe : %s'];

        foreach ([[$strong, $anywhere], [$strong, $announced], [$weak, $announced]] as [$kinds, $texts]) {
            foreach ($kinds as $kind) {
                foreach ($texts as $text) {
                    for ($drawn = 0; $drawn < 300; ++$drawn) {
                        $password = $kind();
                        $quote = ['', '"', "'"][$drawn % 3];
                        self::assertStringNotContainsString($password, SecretMask::hide(str_replace('%s', $quote.$password.$quote, $text)), $text);
                    }
                }
            }
        }
    }

    public function testALongTableOrALongWordIsReadWithoutSlowingDown(): void
    {
        $started = microtime(true);
        $table = str_repeat("2026-10-03;Pièces détachées;7;27,42\n", 2_000);

        self::assertSame($table, SecretMask::hide($table));
        SecretMask::hide(str_repeat('abcdefghij', 2_000).'1;2;3,50');
        SecretMask::hide(str_repeat('"a;', 5_000));
        SecretMask::hide(str_repeat('aB3!xyzt ;', 5_000)."\n".str_repeat('aB3!xyzt ;', 5_000)."\n".str_repeat('aB3!xyzt ;', 5_000));
        self::assertLessThan(5.0, microtime(true) - $started);
    }

    public function testTextsWrittenFromTheMaskedTextGetItsSecretsBack(): void
    {
        $said = 'note que le digicode de mamie est 1987A et le code du portail 4512B';

        self::assertSame(['Digicode de mamie : 1987A ; portail : 4512B'], SecretMask::reveal(['Digicode de mamie : ••• ; portail : •••'], $said));
        self::assertSame(['Digicode de mamie : 1987A', 'Portail : 4512B'], SecretMask::reveal(['Digicode de mamie : •••', 'Portail : •••'], $said), 'd\'une note à l\'autre, dans l\'ordre');
        self::assertNull(SecretMask::reveal(['Digicode de mamie : •••'], $said), 'un secret manquant ne se devine pas');
        self::assertSame(['acheter du pain'], SecretMask::reveal(['acheter du pain'], 'note : acheter du pain'));
    }

    public function testAShortenedTextIsCutBeforeASecretNeverInsideIt(): void
    {
        $text = str_repeat('a ', 195).'mdp : Tr0ub4dor&3 merci';
        $cut = SecretMask::cut($text, 400);

        self::assertStringNotContainsString('Tr0u', $cut);
        self::assertSame($cut, substr($text, 0, \strlen($cut)));
        self::assertSame('court', SecretMask::cut('court', 400));
        self::assertSame('éé', SecretMask::cut('ééé', 2));
    }

    public function testTheMessageOfAFailureKeepsNoKeyPassedInAnAddress(): void
    {
        self::assertSame('HTTP 403 returned for "https://ia.exemple/v1/models/m:generate".', SecretMask::hideInFailure('HTTP 403 returned for "https://ia.exemple/v1/models/m:generate?key=court&alt=sse".'));
    }

    public function testHidingTwiceChangesNothing(): void
    {
        $once = SecretMask::hide('mdp : Tr0ub4dor!42 et carte 4970 1012 3456 7893');

        self::assertSame($once, SecretMask::hide($once));
    }

    public function testTheContactsOfOthersAreHiddenButNotTheNumbersOfARecord(): void
    {
        self::assertSame('Appelez-moi au ••• ou •••, ou écrivez à •••.', SecretMask::hideContacts('Appelez-moi au 06 12 34 56 78 ou +33 6 12 34 56 78, ou écrivez à jean.dupont@exemple.fr.'));
        self::assertSame('SIRET 123 456 789 00012, commande 1234 5678 9012, le 12/12/2026, 1 234,56 €.', SecretMask::hideContacts('SIRET 123 456 789 00012, commande 1234 5678 9012, le 12/12/2026, 1 234,56 €.'));
    }
}
