<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit\Testing;

use ArnaudMoncondhuy\Synapse\ConversationQuery;
use ArnaudMoncondhuy\Synapse\Testing\InMemoryConversations;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\ConversationSearchScenario;
use PHPUnit\Framework\TestCase;

/**
 * La recherche des fils d'un compte sur toutes ses fiches, en mémoire.
 */
final class ConversationQueryTest extends TestCase
{
    public function testTheThreadsOfAnAccountAreFoundAcrossAllItsSubjectsByEveryCriterion(): void
    {
        $kept = new InMemoryConversations();
        ConversationSearchScenario::fill($kept);

        ConversationSearchScenario::find($kept);
    }

    public function testAThreadIsAboutOneSubjectOrNoneAndASearchFindsAtLeastOne(): void
    {
        foreach ([static fn (): ConversationQuery => new ConversationQuery(subject: 'fiche:7', withoutSubject: true), static fn (): ConversationQuery => new ConversationQuery(limit: 0)] as $wrong) {
            try {
                $wrong();
                self::fail('La recherche est mal posée.');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
