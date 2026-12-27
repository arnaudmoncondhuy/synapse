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
    /** Les phrases où ces mots gardent leur sens de tous les jours. */
    private const array IN_THEIR_USUAL_SENSE = ['le droit de faire cette action'];

    /**
     * L'empreinte SHA-256 des noms d'applications et de lieux réels, en minuscules : la liste elle-même
     * n'en écrit aucun. Un nom de plus : `php -r 'echo hash("sha256", "nom");'`.
     */
    private const array REAL_NAMES = [
        '089d59cc3b9956613cfc14e7613a47f891af6b358f96889ff101f281fbcffd74',
        '5a90293aa097f4a9f8226fc86fe7309c68e8a932c8d7fc31600137e5af5cdfb2',
        '63b0c55fb7a0fd101a5aa344a9924eaee5e88f8d1ae448c27e36b7f094f8a200',
        'aed278e9a0067d6644a474b6dc3a9679740b1dd1ea17013de3fee57ec442a0fc',
        'dda820158d142a0b73380cd3efa9ff7d9fa11336e9ba4b3693098964537d61a3',
        'e0da2baa664d4f6d8e989371a073619d20d8ec16a15b080173710de280055120',
    ];

    /** Ce qui ne vient pas du paquet, ou se fabrique en l'utilisant. */
    private const array NOT_OURS = ['vendor', 'var', 'node_modules', '.git'];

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

    public function testNoTextOfTheCodeSaysActionOrFunctionNorATaskPostedByTheAssistant(): void
    {
        $root = \dirname(__DIR__, 2).'/src';
        $files = new \RegexIterator(new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)), '/\.php$/');
        $read = 0;

        foreach ($files as $file) {
            foreach (\PhpToken::tokenize((string) file_get_contents((string) $file)) as $token) {
                // Un nom technique tient en un mot ; une phrase a des espaces.
                if (!$token->is([\T_CONSTANT_ENCAPSED_STRING, \T_ENCAPSED_AND_WHITESPACE]) || !str_contains($token->text, ' ')) {
                    continue;
                }

                ++$read;
                $said = str_replace(self::IN_THEIR_USUAL_SENSE, '', $token->text);

                self::assertDoesNotMatchRegularExpression('/(?<![\w-])(actions?|fonctions?|tâches?(?![^.:«»]{0,30}question)[^.:«»]{0,30} posées?|tâches? se pose(nt)?|pos(er?|é) (une|des|la|les) tâches?|assistant (pose|a posé)|fait poser|c\\\\?\'est (bien )?posé|rien n\\\\?\'a été posé)(?![\w-])/iu', $said, substr((string) $file, \strlen($root) + 1).':'.$token->line.' : une tâche, un outil, une option, et « programmé » pour ce que l\'assistant fera plus tard');
            }
        }

        self::assertGreaterThan(500, $read);
    }

    public function testNothingAPersonReadsCallsALevelAPreset(): void
    {
        $root = \dirname(__DIR__, 2);
        $read = 0;

        foreach (['src', 'templates', 'public/controllers'] as $folder) {
            foreach (new \RegexIterator(new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root.'/'.$folder, \FilesystemIterator::SKIP_DOTS)), '/\.(php|twig|js)$/') as $file) {
                ++$read;
                self::assertDoesNotMatchRegularExpression('/préréglage/iu', (string) file_get_contents((string) $file), substr((string) $file, \strlen($root) + 1).' : ce qu\'une tâche demande à la place d\'un modèle est un niveau');
            }
        }

        self::assertGreaterThan(100, $read);
    }

    public function testThePackageNamesNoneOfTheApplicationsThatInstallIt(): void
    {
        $root = \dirname(__DIR__, 2);
        $files = glob($root.'/*.{md,json,yml,sh}', \GLOB_BRACE) ?: [];

        foreach (['src', 'config', 'templates', 'public', 'tests', 'demo', 'docs', 'qa'] as $folder) {
            $ours = new \RecursiveCallbackFilterIterator(
                new \RecursiveDirectoryIterator($root.'/'.$folder, \FilesystemIterator::SKIP_DOTS),
                static fn (\SplFileInfo $file): bool => !\in_array($file->getFilename(), self::NOT_OURS, true) && !str_starts_with($file->getFilename(), '.env'),
            );

            foreach (new \RegexIterator(new \RecursiveIteratorIterator($ours), '/\.(php|twig|ya?ml|xml|json|js|mjs|css|md|sh|neon)$/') as $file) {
                $files[] = (string) $file;
            }
        }

        self::assertGreaterThan(500, \count($files));
        $named = [];

        foreach ($files as $file) {
            // Un identifiant composé se lit mot par mot : « AtelierMemory », « atelier_fr ».
            preg_match_all('/\p{Lu}+(?!\p{Ll})|\p{Lu}?\p{Ll}+/u', (string) file_get_contents($file), $words);

            foreach (array_unique($words[0]) as $word) {
                if (\in_array(hash('sha256', mb_strtolower($word)), self::REAL_NAMES, true)) {
                    $named[] = substr($file, \strlen($root) + 1).' : '.$word;
                }
            }
        }

        self::assertSame([], $named, 'le paquet vaut pour toute application : un exemple se prend dans l\'atelier de la démo, et ce qui est propre à une application s\'écrit chez elle');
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
