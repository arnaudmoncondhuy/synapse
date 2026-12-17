<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Web;

use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Extension\GithubFlavoredMarkdownExtension;
use League\CommonMark\MarkdownConverter;
use League\CommonMark\Node\Inline\Text;
use League\CommonMark\Node\Node;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\NodeRendererInterface;

/**
 * Le texte d'une réponse, mis en forme pour la page.
 *
 * Rien de ce que dit la réponse ne s'exécute ni ne se charge : le HTML qu'elle contient s'affiche
 * en toutes lettres, un lien qui lancerait du code est retiré, et une image se lit par son texte.
 * Une réponse peut recopier ce qu'un outil a lu ; charger l'image d'une adresse qu'elle dicte
 * enverrait à cette adresse une requête que personne n'a voulue.
 */
final class Markdown
{
    private ?MarkdownConverter $converter = null;

    public function html(string $text): string
    {
        return (string) $this->converter()->convert($text);
    }

    private function converter(): MarkdownConverter
    {
        if (null === $this->converter) {
            $environment = new Environment([
                'html_input' => 'escape',
                'allow_unsafe_links' => false,
                'max_nesting_level' => 20,
            ]);
            $environment->addExtension(new CommonMarkCoreExtension());
            $environment->addExtension(new GithubFlavoredMarkdownExtension());
            $environment->addRenderer(Image::class, new class implements NodeRendererInterface {
                public function render(Node $node, ChildNodeRendererInterface $childRenderer): string
                {
                    $alt = '';

                    foreach ($node->iterator() as $child) {
                        if ($child instanceof Text) {
                            $alt .= $child->getLiteral();
                        }
                    }

                    return htmlspecialchars($alt, \ENT_QUOTES | \ENT_SUBSTITUTE);
                }
            }, 10);
            $this->converter = new MarkdownConverter($environment);
        }

        return $this->converter;
    }
}
