<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit\Bridge;

use ArnaudMoncondhuy\Synapse\Bridge\Web\SettingWords;
use ArnaudMoncondhuy\Synapse\PurposeNames;
use ArnaudMoncondhuy\Synapse\Tests\Fixture\StagedTestPurpose;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SettingWordsTest extends TestCase
{
    #[DataProvider('settings')]
    public function testEachSettingReadsByANameAndAValueInWords(string $path, mixed $value, ?string $name, string $shown): void
    {
        $words = new SettingWords(new PurposeNames(StagedTestPurpose::class), ['write_note' => 'Écrire une note'], ['search_after_mail' => 'Recherche après un mail']);
        $keys = explode('.', $path);

        self::assertSame($name, $words->name($keys));
        self::assertSame($shown, $words->value($keys, $value));
    }

    /**
     * @return iterable<string, array{string, mixed, ?string, string}>
     */
    public static function settings(): iterable
    {
        yield 'une limite' => ['ceilings.daily', 1.5, 'Limite de dépense par jour', '1,5'];
        yield 'la limite d\'une tâche' => ['ceilings.purposes.chat', 2.0, 'Tâche « Répondre dans la discussion » : limite de dépense par jour', '2,0'];
        yield 'un geste compté' => ['ceilings.gestures.write_note.max', 3, 'Geste « Écrire une note » : nombre de fois par personne', '3'];
        yield 'un préréglage' => ['roles.light.thinking', 'low', 'Texte rapide : effort de réflexion', 'légère'];
        yield 'un second secours' => ['roles.light.fallbacks.1', 'claude', 'Texte rapide : modèle de secours n° 2', 'claude'];
        yield 'un étage' => ['purposes.chat.stages.quick.role', 'strong', 'Tâche « Répondre dans la discussion », étage « Répondre vite » : préréglage', 'puissant'];
        yield 'une zone' => ['zones.default', 'eu', 'Où les données sont traitées', 'en Europe'];
        yield 'un outil' => ['tools.write_note', 'off', 'Outil « Écrire une note »', 'désactivé'];
        yield 'une protection du paquet' => ['protections.contacts', 'off', 'Protection « Aucun moyen de contact »', 'coupée'];
        yield 'une protection de l\'application' => ['protections.search_after_mail', 'on', 'Protection « Recherche après un mail »', 'active'];
        yield 'un prix' => ['models.claude.prices.0.input', 0.25, 'Modèle « claude » : prix, envoi', '0,25'];
        yield 'une région' => ['models.claude.region', 'global', 'Modèle « claude » : région', 'monde entier'];
        yield 'un réglage inconnu garde son chemin' => ['autre.chose', true, null, 'oui'];
        yield 'un réglage inconnu d\'une tâche aussi' => ['purposes.chat.autre', 'x', null, 'x'];
    }
}
