<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tests\Unit;

use ArnaudMoncondhuy\Synapse\Bridge\Web\AdminController;
use ArnaudMoncondhuy\Synapse\Feature;
use PHPUnit\Framework\TestCase;

/**
 * Les mots des écrans : l'IA fait une tâche, se sert d'outils, dans les limites des options.
 */
final class VocabularyTest extends TestCase
{
    public function testNoScreenSaysActionOrFunctionForWhatIsAToolOrAnOption(): void
    {
        $root = \dirname(__DIR__, 2);
        $files = new \RegexIterator(new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root.'/templates', \FilesystemIterator::SKIP_DOTS)), '/\.twig$/');
        $read = 0;

        foreach ($files as $file) {
            ++$read;
            $said = self::said((string) file_get_contents((string) $file));

            self::assertDoesNotMatchRegularExpression('/(?<![\w-])(actions?|fonctions?)(?![\w-])/iu', $said, substr((string) $file, \strlen($root) + 1).' : ce que l\'assistant prend en main est un outil, ce qui se coupe est une option');
        }

        self::assertGreaterThan(20, $read);

        foreach ([...AdminController::TRACE_VIEWS, ...array_map(static fn (Feature $feature): string => $feature->label().' '.$feature->description(), Feature::cases())] as $words) {
            self::assertDoesNotMatchRegularExpression('/\b(actions?|fonctions?)\b/iu', $words);
        }
    }

    /**
     * Ce qu'un gabarit peut dire à une personne : sans ses commentaires, ni ses attributs de
     * branchement, ni les variables qu'il imprime telles quelles.
     */
    private static function said(string $template): string
    {
        return (string) preg_replace([
            '/\{#.*?#\}/s',
            '/\b(?:data-action|action|data-slot|data-select-target|href|name)="[^"]*"/',
            '/\{\{\s*action\s*\}\}/',
        ], ' ', $template);
    }
}
