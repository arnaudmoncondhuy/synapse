<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Tool;

use ArnaudMoncondhuy\Synapse\Agent\CodeNotRun;
use ArnaudMoncondhuy\Synapse\Agent\CodeRun;
use ArnaudMoncondhuy\Synapse\Agent\CodeSandbox;
use ArnaudMoncondhuy\Synapse\Agent\ComputedResult;
use ArnaudMoncondhuy\Synapse\Agent\Labeled;
use ArnaudMoncondhuy\Synapse\Agent\NeedsFeature;
use ArnaudMoncondhuy\Synapse\Agent\RunScope;
use ArnaudMoncondhuy\Synapse\Conversations;
use ArnaudMoncondhuy\Synapse\Feature;
use ArnaudMoncondhuy\Synapse\Fence;
use ArnaudMoncondhuy\Synapse\ReferencedFiles;
use ArnaudMoncondhuy\Synapse\ToolPermission;
use ArnaudMoncondhuy\Synapse\ToolStep;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;
use Symfony\AI\Platform\Message\Content\File;
use Symfony\AI\Platform\Tool\ToolEffectHints;

/**
 * Exécute un programme Python que le modèle écrit, dans le bac à sable ({@see CodeSandbox}), avec
 * les fichiers de la conversation qu'il nomme. Le programme ne voit ni l'application, ni internet,
 * et rien n'en reste après le passage.
 */
#[ToolPermission(ToolPermission::ANYONE)]
#[AsTool(CodeSandbox::TOOL, 'Exécute un programme Python et te rend ce qu\'il affiche. Sers-t\'en pour lire et résumer un fichier de la conversation, dessiner un graphique, faire un tableur, mener un long calcul (un prêt, un échéancier, une simulation, beaucoup de lignes) ou un calcul que la personne voudra relire. Pas pour une addition, une durée ou un solde de quelques nombres : réponds directement. Chaque passage repart de zéro : donne un programme complet, qui affiche avec print() ce que tu veux lire. Bibliothèques : numpy, openpyxl, matplotlib ; ni pandas, ni internet. Un fichier que le programme écrit dans le dossier courant (« graphique.png », « resume.xlsx ») est remis à la personne avec ta réponse : cite-le par son nom, sans lien ni image. Dix secondes au plus.', effectHints: new ToolEffectHints(readOnlyHint: true, destructiveHint: false, openWorldHint: false))]
#[ToolStep(CodeSandbox::STEP)]
final readonly class RunCodeTool implements Labeled, NeedsFeature
{
    /** Ce que le modèle lit au plus de ce que le programme a affiché, en caractères. */
    public const int SHOWN = 20_000;

    /** Ce que le modèle lit au plus de la sortie d'erreur, en caractères. */
    public const int SHOWN_ERROR = 4_000;

    /** Ce que le bac à sable accepte comme nom de fichier. */
    private const string PLAIN_NAME = '/[^\p{L}\p{N}_ .,()\'-]/u';

    private const array STOPPED = [
        CodeRun::TIME => 'Le programme a été arrêté : il a dépassé dix secondes. Fais plus court.',
        CodeRun::MEMORY => 'Le programme a été arrêté : il a demandé trop de mémoire.',
        CodeRun::OUTPUT => 'Le programme a été arrêté : il a affiché trop de texte.',
    ];

    private const array IGNORED = [
        'name' => 'son nom ne convient pas',
        'size' => 'trop gros, ou trop de fichiers',
    ];

    public static function label(): string
    {
        return 'Calculer en Python';
    }

    public static function feature(): Feature
    {
        return Feature::RunCode;
    }

    public function __construct(
        private CodeSandbox $sandbox,
        private Conversations $conversations,
        private RunScope $scope,
        private ?ReferencedFiles $referenced = null,
    ) {
    }

    /**
     * @param string       $code  le programme Python complet
     * @param list<string> $files le nom exact des pièces jointes de la conversation que le programme ouvre, posées dans son dossier ; aucune, si tu ne l'indiques pas
     */
    public function __invoke(string $code, array $files = []): ComputedResult
    {
        $given = [];
        $renamed = [];

        foreach ($files as $asked) {
            $name = Fence::name($asked);
            $plain = self::plainName($name);
            $given[$plain] = $this->contentOf($name);

            if ($plain !== $name) {
                $renamed[] = \sprintf('« %s » s\'y appelle « %s »', $name, $plain);
            }
        }

        $run = $this->sandbox->run($code, $given);
        $context = $this->scope->context();
        $kept = null !== $context?->conversation && !$context->rehearsal && !$context->background;

        return new ComputedResult(
            implode(' ', array_filter([
                null !== $run->stopped ? self::STOPPED[$run->stopped] ?? 'Le programme a été arrêté.' : (0 === $run->exitCode ? 'Le programme a fini.' : 'Le programme s\'est arrêté sur une erreur.'),
                null === $run->stopped && 0 === $run->exitCode && '' === trim($run->stdout) && [] === $run->files ? 'Il n\'a rien affiché : affiche avec print() ce que tu veux lire.' : '',
                [] === $renamed ? '' : 'Dans son dossier, '.implode(', ', $renamed).'.',
                [] === $run->files || $kept ? '' : 'Les fichiers produits ne se gardent pas ici : la personne ne les recevra pas.',
            ])),
            self::shown($run),
            array_map(static fn (string $name, string $bytes): File => new File($bytes, self::typeOf($bytes), $name), array_map(strval(...), array_keys($run->files)), $run->files),
            [] !== $given,
        );
    }

    private static function shown(CodeRun $run): string
    {
        $parts = [];
        $output = trim(mb_scrub($run->stdout));
        $error = trim(mb_scrub($run->stderr));

        if ('' !== $output) {
            $parts[] = "Affiché :\n".(mb_strlen($output) > self::SHOWN ? mb_substr($output, 0, self::SHOWN)."\n[La suite est coupée : affiche moins de texte.]" : $output);
        }

        if ('' !== $error) {
            // La cause d'une erreur Python est à la fin.
            $parts[] = "Erreurs et avertissements :\n".(mb_strlen($error) > self::SHOWN_ERROR ? '[…] '.mb_substr($error, -self::SHOWN_ERROR) : $error);
        }

        if ([] !== $run->files) {
            $parts[] = 'Fichiers produits : '.implode(', ', array_map(static fn (int|string $name): string => '« '.$name.' »', array_keys($run->files))).'.';
        }

        if ([] !== $run->ignored) {
            $parts[] = 'Fichiers non rendus : '.implode(', ', array_map(static fn (array $file): string => \sprintf('« %s » (%s)', Fence::name($file['name']), self::IGNORED[$file['reason']] ?? 'ce n\'est pas un fichier lisible'), $run->ignored)).'.';
        }

        return implode("\n\n", $parts);
    }

    /**
     * Le dernier fichier de ce nom dans la conversation : joint ou cité par la personne, ou produit
     * par un calcul d'avant.
     */
    private function contentOf(string $name): string
    {
        $context = $this->scope->context();

        if (null === $context?->conversation) {
            throw new CodeNotRun('cette réponse ne fait partie d\'aucune conversation, il n\'y a pas de pièce jointe à ouvrir.');
        }

        $names = [];
        $found = null;

        foreach ($this->conversations->messages($context->conversation, 0, false) as $message) {
            foreach ($message->files() as $place => $part) {
                $names[] = $named = Fence::name(\is_string($part['name'] ?? null) ? $part['name'] : '');
                $found = $named === $name ? [$message->id, $place] : $found;
            }

            foreach ($message->references() as $part) {
                $names[] = $named = Fence::name($part['name']);
                $found = $named === $name ? $part['reference'] : $found;
            }
        }

        $content = \is_string($found)
            ? $this->referenced?->open($found, $context->account)?->bytes
            : (null === $found ? null : $this->conversations->attachment($context->conversation, $found[0], $found[1])?->bytes);

        return $content ?? throw new CodeNotRun([] === $names ? 'cette conversation n\'a aucune pièce jointe.' : \sprintf('aucune pièce jointe de cette conversation ne s\'ouvre sous le nom « %s ». Celles qu\'elle contient : %s.', $name, implode(', ', array_map(static fn (string $known): string => '« '.$known.' »', array_values(array_unique($names))))));
    }

    /**
     * Le nom tel que le bac à sable l'accepte : une lettre ou un chiffre d'abord, sans dossier, en
     * 60 signes au plus, l'extension gardée.
     */
    private static function plainName(string $name): string
    {
        $plain = (string) preg_replace(self::PLAIN_NAME, '_', $name);
        $plain = 1 === preg_match('/^[\p{L}\p{N}_]/u', $plain) ? $plain : '_'.$plain;

        return mb_strlen($plain) > 60 ? mb_substr($plain, 0, 45).mb_substr($plain, -15) : $plain;
    }

    /**
     * Le type tiré du contenu, comme pour un fichier joint.
     */
    private static function typeOf(string $bytes): string
    {
        return new \finfo(\FILEINFO_MIME_TYPE)->buffer($bytes) ?: 'application/octet-stream';
    }
}
