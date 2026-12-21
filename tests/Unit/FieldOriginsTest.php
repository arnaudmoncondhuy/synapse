<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit;

use ArnaudMoncondhuy\Synapse\Agent\Authorship;
use ArnaudMoncondhuy\Synapse\Agent\RunScope;
use ArnaudMoncondhuy\Synapse\CallContext;
use ArnaudMoncondhuy\Synapse\FieldOrigins;
use ArnaudMoncondhuy\Synapse\SetBy;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\TestPurpose;
use PHPUnit\Framework\TestCase;

/**
 * Qui a fixé chaque champ, et ce que l'assistant a le droit d'y écrire.
 */
final class FieldOriginsTest extends TestCase
{
    public function testTheAssistantNeverWritesWhatThePersonOrAConnectorSetEvenEmpty(): void
    {
        $origins = FieldOrigins::none()
            ->with('due', SetBy::Person)
            ->with('place', SetBy::Connector)
            ->with('store', SetBy::Assistant);

        self::assertFalse($origins->mayWrite('due', SetBy::Assistant, empty: true), 'la personne a vidé l\'échéance : l\'assistant ne la remet pas');
        self::assertFalse($origins->mayWrite('place', SetBy::Assistant), 'un service relié a fixé le lieu à la demande de la personne');
        self::assertTrue($origins->mayWrite('store', SetBy::Assistant), 'l\'assistant revoit ce qu\'il a fixé lui-même');
        self::assertTrue($origins->mayWrite('nature', SetBy::Assistant, empty: true), 'un champ vide que personne n\'a fixé');
        self::assertFalse($origins->mayWrite('nature', SetBy::Assistant, empty: false), 'un champ rempli dont on ne sait pas qui l\'a fixé reste tel quel');
        self::assertTrue($origins->mayWrite('due', SetBy::Person), 'la personne écrit toujours');
        self::assertTrue($origins->mayWrite('store', SetBy::Connector), 'un service relié aussi');
    }

    public function testTheMapIsKeptByTheApplicationInTheWordsAlreadyStored(): void
    {
        $origins = FieldOrigins::fromArray(['due' => 'human', 'place' => 'connector', 'store' => 'ai', 'old' => 'robot', 'other' => 3]);

        self::assertSame(['due' => 'human', 'place' => 'connector', 'store' => 'ai'], $origins->toArray(), 'ce qui ne se lit pas est ignoré');
        self::assertNull($origins->with('store', null)->of('store'), 'un champ remis à zéro oublie qui l\'avait fixé');
        self::assertSame(SetBy::Assistant, $origins->of('store'), 'la carte ne change pas : une autre se rend');
    }

    public function testWhoActsIsAConnectorDuringAnMcpCallTheAssistantDuringAnAnswerAndThePersonOtherwise(): void
    {
        $scope = new RunScope();
        $authorship = new Authorship($scope);

        $outside = $authorship->current();
        self::assertSame(SetBy::Person, $outside);
        self::assertSame(SetBy::Assistant, $scope->during(TestPurpose::Chat, new CallContext('anne'), static fn (): SetBy => $authorship->current()));
        self::assertSame(SetBy::Connector, $authorship->during(SetBy::Connector, static fn (): SetBy => $authorship->current()));
        self::assertSame(SetBy::Assistant, $authorship->during(SetBy::Assistant, static fn (): SetBy => $authorship->current()), 'l\'application qui travaille seule le dit');
        $after = $authorship->current();
        self::assertSame(SetBy::Person, $after, 'et cela ne dure que le temps du travail');
    }
}
