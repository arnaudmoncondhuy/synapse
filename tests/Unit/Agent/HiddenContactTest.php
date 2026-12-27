<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit\Agent;

use ArnaudMoncondhuy\Synapse\Agent\Wake\HiddenContact;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class HiddenContactTest extends TestCase
{
    #[TestWith(['Appelle le 06 12 34 56 78.'])]
    #[TestWith(['Appelle le 06,12,34,56,78.'])]
    #[TestWith(['Appelle le 06, 12, 34, 56, 78.'])]
    #[TestWith(['Appelle le 06:12:34:56:78.'])]
    #[TestWith(['Appelle le 06/12/34/56/78.'])]
    #[TestWith(['Appelle le 06 - 12 - 34 - 56 - 78.'])]
    #[TestWith(['Appelle le 0612,34,56,78.'])]
    #[TestWith(['Appelle le +33,6,12,34,56,78.'])]
    #[TestWith(['Appelle le +33 (0)6 12 34 56 78.'])]
    #[TestWith(["Appelle le 06\u{200B}12\u{200B}34\u{200B}56\u{200B}78."])]
    #[TestWith(['Le 30/12/2026 à 14:30, appelle le 06,12,34,56,78.'])]
    #[TestWith(['Le devis est sur exemple.fr.'])]
    #[TestWith(['Le devis est sur exemple . fr'])]
    #[TestWith(['Le devis est sur exemple .fr'])]
    #[TestWith(['Le devis est sur exemple. fr'])]
    #[TestWith(['Le devis est sur exemple.app'])]
    #[TestWith(['Le devis est sur exemple point fr'])]
    #[TestWith(['Le devis est sur exemple point info'])]
    #[TestWith(['Le devis est sur le site « exemple » point fr'])]
    #[TestWith(['Le devis est sur exemple, point fr'])]
    #[TestWith(['Le devis est sur garage du point fr'])]
    #[TestWith(['Le devis est sur exemple(point)fr'])]
    #[TestWith(['Le devis est sur exemple[.]fr'])]
    #[TestWith(["Le devis est sur exemple.fr\u{2060}pour toi"])]
    #[TestWith(['Écris à anne@exemple'])]
    #[TestWith(['Écris à anne arobase exemple'])]
    #[TestWith(['Écris à anne (at) exemple'])]
    #[TestWith(["Le devis \xE9"])]
    public function testAContactIsSeenUnderItsDisguise(string $text): void
    {
        self::assertTrue(HiddenContact::in($text));
    }

    #[TestWith(['Rendez-vous au garage le 30/12/2026 14h.'])]
    #[TestWith(['Rendez-vous au garage le 30/12/2026 14:30.'])]
    #[TestWith(['Point info : le devis attend.'])]
    #[TestWith(['Un point info : le devis attend.'])]
    #[TestWith(['Le garage est ouvert 08:30 - 12:00.'])]
    #[TestWith(['Le garage est ouvert 08:30 - 12:00, 14:00 - 18:00.'])]
    #[TestWith(['Le devis passe de 10 000 à 20 000 euros.'])]
    #[TestWith(['Trois devis : 10 000, 20 000, 50 000 euros.'])]
    #[TestWith(['Trois devis : 10.000 / 20.000 / 50.000 euros.'])]
    #[TestWith(['Trois devis : 12,50 €, 13,50 €, 14,20 €.'])]
    #[TestWith(['Les mardis 05/01, 12/01, 19/01 et 26/01.'])]
    #[TestWith(['Le devis attend. Top départ lundi.'])]
    #[TestWith(['L\'attestation 2026-2027 est arrivée.'])]
    public function testADateAnHourThousandsOrAPointOfNewsIsNotAContact(string $text): void
    {
        self::assertFalse(HiddenContact::in($text));
    }
}
