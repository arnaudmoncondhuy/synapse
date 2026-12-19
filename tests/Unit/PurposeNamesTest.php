<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit;

use ArnaudMoncondhuy\Synapse\PurposeNames;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\IntPurpose;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\LabelledTestPurpose;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\TestPurpose;
use PHPUnit\Framework\TestCase;

final class PurposeNamesTest extends TestCase
{
    public function testAPurposeTheApplicationNamesIsReadByItsNameAndAnyOtherByItsValue(): void
    {
        $labelled = new PurposeNames(LabelledTestPurpose::class);

        self::assertSame('Trier une note', $labelled->name('sorting'));
        self::assertSame('Trier une note', $labelled->label('sorting'));
        self::assertSame('ancienne · lecture', $labelled->name('ancienne.lecture'), 'un usage du journal que l\'application ne déclare plus garde sa valeur');
        self::assertNull($labelled->label('ancienne.lecture'));

        foreach ([new PurposeNames(TestPurpose::class), new PurposeNames(), new PurposeNames(IntPurpose::class)] as $plain) {
            self::assertSame('sorting', $plain->name('sorting'), 'sans nom donné, la valeur s\'affiche comme avant');
            self::assertSame('learning · atelier', $plain->name('learning.atelier'));
            self::assertNull($plain->label('sorting'));
        }
    }
}
