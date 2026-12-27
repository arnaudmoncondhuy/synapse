<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse\Bridge\Web;

use ArnaudMoncondhuy\Synapse\Agent\PageToolbox;
use ArnaudMoncondhuy\Synapse\WebSource;

/**
 * La lecture d'une page web, telle que le bilan d'une réponse la montre. Le titre et les étapes
 * portent des mots de la page : ils s'écrivent en texte simple.
 */
final readonly class ShownPage
{
    /**
     * @param list<string>    $steps ce qui a été fait, en mots simples
     * @param string|null     $url   l'adresse de la dernière page ; nulle quand elle n'est pas sûre
     * @param string          $title son titre, ou le nom de son site
     * @param BubbleFile|null $image ce qu'elle montrait ; nulle quand le site a refusé
     */
    private function __construct(
        public array $steps,
        public ?string $url,
        public string $title,
        public ?BubbleFile $image,
    ) {
    }

    /**
     * Le site où mène l'adresse : la page peut porter le titre d'un autre.
     */
    public function site(): string
    {
        return PageToolbox::site($this->url ?? '');
    }

    /**
     * @param array<mixed> $page ce que la conversation garde de la lecture
     */
    public static function kept(array $page, ?BubbleFile $image): self
    {
        $source = \is_string($page['url'] ?? null) ? WebSource::safe($page['url'], \is_string($page['title'] ?? null) ? $page['title'] : '') : null;

        return new self(array_values(array_filter(\is_array($page['steps'] ?? null) ? $page['steps'] : [], \is_string(...))), $source?->url, $source->title ?? '', $image);
    }
}
