<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit;

use ArnaudMoncondhuy\Synapse\Agent\ThinkingFilter;
use ArnaudMoncondhuy\Synapse\LinkCheck;
use ArnaudMoncondhuy\Synapse\OutputGuard;
use PHPUnit\Framework\TestCase;

/**
 * Ce qu'une réponse ne montre jamais, quoi que le modèle écrive.
 */
final class OutputGuardTest extends TestCase
{
    public function testTheDraftOfTheModelBetweenThinkingTagsIsNeverShownEvenUnclosed(): void
    {
        self::assertSame('Bonjour.', OutputGuard::withoutThinking("<think>Je dois saluer.</think>\n\nBonjour."));
        self::assertSame('Bonjour.', OutputGuard::withoutThinking('<THINKING>brouillon</THINKING>Bonjour.'));
        self::assertSame('Avant. ', OutputGuard::withoutThinking('Avant. <think>coupé par la limite'));
        self::assertSame('Le signe < reste.', OutputGuard::withoutThinking('Le signe < reste.'));
    }

    public function testTheDraftIsAlsoHeldBackWhileTheAnswerArrivesEvenWhenATagIsCutInTwo(): void
    {
        $filter = new ThinkingFilter();
        $shown = '';

        foreach (['<thi', 'nk>je réfléchis', ' encore</th', 'ink>', 'Bonjour', ' <', 'b>Anne</b>'] as $chunk) {
            $shown .= $filter->push($chunk);
        }

        self::assertSame('Bonjour <b>Anne</b>', $shown.$filter->flush());
    }

    public function testOnlyABracketHoldingNothingButToolNamesIsRemoved(): void
    {
        $tools = ['create_person', 'update_person', 'delete'];

        self::assertSame('J\'ai créé la fiche.', OutputGuard::withoutToolCitations('J\'ai créé la fiche [create_person, update_person].', $tools));
        self::assertSame('Supprimé.', OutputGuard::withoutToolCitations('Supprimé [`delete`].', $tools));
        self::assertSame('[x] fait, [voir](https://exemple.fr), [une remarque], [look_up]', OutputGuard::withoutToolCitations('[x] fait, [voir](https://exemple.fr), [une remarque], [look_up]', $tools));
    }

    public function testALinkToAPageOfTheApplicationThatDoesNotExistKeepsOnlyItsLabelAndOtherSitesAreNeverTouched(): void
    {
        $guard = new OutputGuard(new class implements LinkCheck {
            public function exists(string $path): bool
            {
                return '/dossiers/14' === $path;
            }
        }, ['atelier.exemple.fr']);

        self::assertSame(
            'Voir [le dossier](/dossiers/14?onglet=suivi), les projets, la fiche et [la doc](https://symfony.com/x) ![image](/inventee.png)',
            $guard->clean('Voir [le dossier](/dossiers/14?onglet=suivi), [les projets](/projects/), [la fiche](https://atelier.exemple.fr/fiches/9) et [la doc](https://symfony.com/x) ![image](/inventee.png)'),
        );
    }
}
