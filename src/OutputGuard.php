<?php

declare(strict_types=1);

namespace ArnaudMoncondhuy\Synapse;

/**
 * Ce qu'une réponse ne montre jamais, quoi que le modèle écrive : son brouillon entre balises de
 * réflexion, les noms techniques des outils qu'il cite entre crochets, et les liens vers des pages
 * de l'application qui n'existent pas, réduits à leur libellé.
 *
 * Un lien vers un autre site n'est jamais touché : seuls les chemins de l'application, et les
 * adresses de ses propres hôtes, se vérifient.
 */
final readonly class OutputGuard
{
    private const string THINKING = '/<(think|thinking|reasoning)>.*?(?:<\/\1>|$)/is';

    private const string LINK = '/(?<!!)\[([^\]\n]+)\]\(([^)\s]+)\)/u';

    /**
     * @param list<string> $hosts les hôtes de l'application, dont les adresses se vérifient aussi
     */
    public function __construct(
        private ?LinkCheck $links = null,
        private array $hosts = [],
    ) {
    }

    /**
     * @param list<string> $tools les noms des outils que le modèle pouvait citer
     */
    public function clean(string $text, array $tools = []): string
    {
        $clean = self::withoutToolCitations(self::withoutThinking($text), $tools);

        return null === $this->links ? $clean : $this->withoutInventedLinks($clean);
    }

    public static function withoutThinking(string $text): string
    {
        if (!preg_match('/<(think|thinking|reasoning)>/i', $text)) {
            return $text;
        }

        return ltrim(preg_replace(self::THINKING, '', $text) ?? $text);
    }

    /**
     * Retire un crochet qui ne contient que des noms d'outils, avec les blancs qui le précèdent.
     * Une case à cocher, un lien ou une remarque entre crochets ne bougent pas.
     *
     * @param list<string> $tools
     */
    public static function withoutToolCitations(string $text, array $tools): string
    {
        if ([] === $tools || !str_contains($text, '[')) {
            return $text;
        }

        $name = '(?:'.implode('|', array_map(static fn (string $tool): string => preg_quote($tool, '/'), $tools)).')';

        return preg_replace(\sprintf('/[ \t]*\[`?%1$s`?(?:,[ \t]*`?%1$s`?)*\](?!\()/', $name), '', $text) ?? $text;
    }

    private function withoutInventedLinks(string $text): string
    {
        return preg_replace_callback(self::LINK, function (array $link): string {
            $parts = parse_url($link[2]);

            if (false === $parts || !isset($parts['path'])) {
                return $link[0];
            }

            $host = $parts['host'] ?? null;
            $ours = null === $host
                ? str_starts_with($link[2], '/') && !str_starts_with($link[2], '//')
                : \in_array(mb_strtolower($host), array_map(mb_strtolower(...), $this->hosts), true);

            return !$ours || true === $this->links?->exists($parts['path']) ? $link[0] : $link[1];
        }, $text) ?? $text;
    }
}
