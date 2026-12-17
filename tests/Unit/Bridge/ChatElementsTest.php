<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit\Bridge;

use ArnaudMoncondhuy\Synapse\Bridge\Web\Markdown;
use PHPUnit\Framework\TestCase;

/**
 * Les règles de la fenêtre de discussion qui tiennent à ses fichiers : ce que dessinent les
 * éléments, ce que placent les assemblages, et ce que la feuille de style s'autorise.
 */
final class ChatElementsTest extends TestCase
{
    private const string TEMPLATES = __DIR__.'/../../../templates/chat';

    /** Les balises qui dessinent quelque chose : un assemblage n'en écrit aucune. */
    private const string DRAWING = '/<(button|form|textarea|input|article|nav|details|summary|template|ul|ol|li|p|h[1-6]|a|label|header)[\s>]/';

    public function testAnAssemblyOnlyPlacesElements(): void
    {
        foreach (self::assemblies() as $file) {
            $markup = (string) preg_replace('/\{#.*?#\}/s', '', (string) file_get_contents($file));

            self::assertDoesNotMatchRegularExpression(self::DRAWING, $markup, basename($file).' dessine lui-même au lieu de placer des éléments');
        }
    }

    public function testEveryElementIsPlacedByAnAssembly(): void
    {
        $placed = implode("\n", array_map(static fn (string $file): string => (string) file_get_contents($file), [...self::assemblies(), ...self::elements()]));

        foreach (self::elements() as $file) {
            self::assertStringContainsString('@Synapse/chat/elements/'.basename($file), $placed, basename($file).' n\'est placé nulle part');
        }
    }

    public function testTheChatStylesheetCitesOnlyDesignSystemAliases(): void
    {
        $sheet = (string) preg_replace('#/\*.*?\*/#s', '', (string) file_get_contents(__DIR__.'/../../../public/chat.css'));
        $tokens = (string) file_get_contents(__DIR__.'/../../../vendor/arnaudmoncondhuy/design-system/public/tokens.css');

        preg_match_all('/var\((--[a-z0-9-]+)/', $sheet, $cited);
        self::assertNotEmpty($cited[1]);

        foreach (array_unique($cited[1]) as $alias) {
            if (str_starts_with($alias, '--synapse-')) {
                continue;
            }

            self::assertMatchesRegularExpression('/^\s*'.preg_quote($alias, '/').':/m', $tokens, $alias.' n\'est pas un alias du design system');
        }

        self::assertDoesNotMatchRegularExpression('/#[0-9a-f]{3,8}\b|\brgba?\(|\bhsla?\(|\b\d+(\.\d+)?px\b/i', $sheet, 'une couleur ou une taille est écrite en dur');
    }

    public function testNothingAnAnswerSaysRunsOrLoadsInThePage(): void
    {
        $html = new Markdown()->html("**Gras**\n\n<script>alert(1)</script>\n\n[piège](javascript:alert(1)) [site](https://example.org)\n\n![suivi](https://pisteur.example/p.png)");

        self::assertStringContainsString('<strong>Gras</strong>', $html);
        self::assertStringContainsString('&lt;script&gt;', $html);
        self::assertStringNotContainsString('<script', $html);
        self::assertStringNotContainsString('javascript:', $html);
        self::assertStringContainsString('<a href="https://example.org">site</a>', $html);
        self::assertStringNotContainsString('<img', $html, 'une image dictée par la réponse ne se charge pas');
        self::assertStringContainsString('suivi', $html);
    }

    public function testTheScriptWritesNoMarkupOfItsOwn(): void
    {
        $script = (string) file_get_contents(__DIR__.'/../../../public/controllers/synapse_chat_controller.js');

        self::assertDoesNotMatchRegularExpression('/createElement\(|insertAdjacentHTML/', $script, 'les bulles, cartes et noms de fichier viennent des modèles des éléments');
    }

    /**
     * @return list<string>
     */
    private static function assemblies(): array
    {
        return glob(self::TEMPLATES.'/*.html.twig') ?: [];
    }

    /**
     * @return list<string>
     */
    private static function elements(): array
    {
        return glob(self::TEMPLATES.'/elements/*.html.twig') ?: [];
    }
}
