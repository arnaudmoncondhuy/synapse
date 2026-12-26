<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit;

use ArnaudMoncondhuy\Synapse\SecretMask;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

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
